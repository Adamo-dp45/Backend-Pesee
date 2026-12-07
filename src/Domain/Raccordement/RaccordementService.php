<?php

namespace App\Domain\Raccordement;

use App\Domain\Enum\Role;
use App\Domain\Enum\StatutPoste;
use App\Domain\Licence\Licence;
use App\Domain\Licence\LicenceVerifier;
use App\Domain\Service\CompteMachineService;
use App\Entity\Entreprise;
use App\Entity\Poste;
use App\Entity\Site;
use App\Entity\User;
use App\Repository\EntrepriseRepository;
use App\Repository\PosteRepository;
use App\Repository\SiteRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/*
    - La réception d'un raccordement initié par le poste. Tout le flux est ici : contrôle de la
      licence, rapprochement de l'entreprise, création du site et de son compte machine,
      enregistrement du poste, et le code qui lui sert de badge.

    - CE QUE LE POSTE DÉCIDE, ET CE QU'IL NE DÉCIDE PAS. Il décide de son code de site et de l'état
      civil de son fondateur, parce que personne d'autre ne les connaît. Il ne décide ni du nom, ni
      de la référence, ni du contact de l'entreprise : ceux-là viennent du bloc 'company' de la
      licence SIGNÉE, donc ni saisis ni modifiables à la barrière.

    - UNE SEULE TRANSACTION, comme l'inscription d'une entreprise l'est déjà. Une entreprise sans
      fondateur, ou un site sans compte machine, ne se rattraperait qu'en SQL.

    - LE SITE CRÉÉ ENGENDRE SON COMPTE MACHINE, par 'CompteMachineService', exactement comme la
      déclaration d'un pont bascule depuis le web. Le mot de passe engendré est haché et enregistré,
      mais N'EST RENDU NULLE PART : c'est ce qui empêche un poste déclassé en Basic de contourner le
      contrôle de formule en repassant par 'login_check'. Ce n'est pas un oubli à corriger.

    - L'IDEMPOTENCE repose sur 'installation_id'. Une réponse perdue en route fait réessayer le
      poste ; il retombe sur son propre enregistrement et reçoit 'deja_raccorde: true', sans que
      rien ne soit créé deux fois. Le code, lui, n'est PAS redonné — le serveur ne l'a plus.
*/
class RaccordementService
{
    public function __construct(
        private LicenceVerifier $licences,
        private CompteMachineService $compteMachine,
        private EntityManagerInterface $em,
        private EntrepriseRepository $entrepriseRepository,
        private SiteRepository $siteRepository,
        private UserRepository $userRepository,
        private PosteRepository $posteRepository,
        private UserPasswordHasherInterface $hasher,
        private LoggerInterface $logger
    )
    {
    }

    /**
     * @param array<string, mixed> $corps
     *
     * @return array{statut: int, corps: array<string, mixed>}
     */
    public function raccorder(array $corps, \DateTimeImmutable $maintenant): array
    {
        $requete = $this->lireLaRequete($corps, ['site.code', 'site.libelle', 'fondateur.nom', 'fondateur.prenom', 'fondateur.email']);
        $licence = $this->controlerLaLicence($requete, $maintenant);

        /*
            - Le rejeu se teste AVANT tout le reste, et avant même 'licence_deja_utilisee' : un poste
              qui réessaie après une réponse perdue porte forcément sa propre licence, et le refuser
              parce qu'il la « réutilise » le bloquerait pour toujours.
        */
        $existant = $this->posteRepository->findParInstallation($requete['installation_id']);

        if($existant !== null) {
            return ['statut' => 200, 'corps' => [
                'code_poste' => null,
                'deja_raccorde' => true,
                'entreprise' => ['code' => $existant->getEntreprise()?->getCodeentreprise()],
                'site' => ['code' => $existant->getSite()?->getCode()],
                'poste' => ['id' => $existant->getId(), 'statut' => $existant->getStatut()->value],
            ]];
        }

        if($this->posteRepository->findAutreActifAvecLicence($licence->id) !== null) {
            throw new RaccordementRefuse(Refus::LICENCE_DEJA_UTILISEE);
        }

        $codePoste = CodePoste::engendrer();
        $poste = null;

        $this->em->wrapInTransaction(function() use ($requete, $licence, $codePoste, &$poste): void {
            $entreprise = $this->entrepriseRepository->findOneByCode($licence->codeentreprise)
                ?? $this->creerEntreprise($licence, $requete['fondateur']);

            $site = $this->resoudreSite($requete['site'], $entreprise);
            $poste = $this->enregistrerPoste($requete, $licence, $site, $codePoste);
        });

        $this->logger->info('Poste raccordé : {installation} sur le site {site}', [
            'installation' => $requete['installation_id'],
            'site' => $poste?->getSite()?->getCode(),
        ]);

        return ['statut' => 201, 'corps' => [
            'code_poste' => $codePoste, // La seule et unique fois où il est lisible
            'deja_raccorde' => false,
            'site' => ['code' => $poste?->getSite()?->getCode()],
            'invitation' => $this->invitation(),
        ]];
    }

    /**
     * Le poste est retrouvé par 'installation_id' ET 'machine', jamais par son code : c'est
     * justement ce code qui peut manquer. Cette route ne crée JAMAIS rien — ni entreprise, ni site,
     * ni poste, ni invitation — et ne déplace jamais un poste d'une entreprise ou d'un site à un autre.
     *
     * @param array<string, mixed> $corps
     *
     * @return array{statut: int, corps: array<string, mixed>}
     */
    public function mettreAJour(array $corps, \DateTimeImmutable $maintenant): array
    {
        $requete = $this->lireLaRequete($corps, ['site_code']);
        $type = is_string($corps['type'] ?? null) ? trim((string) $corps['type']) : '';

        if(!in_array($type, ['raccordement', 'licence'], true)) {
            throw RaccordementRefuse::champsInvalides(['type' => 'Le type doit valoir « raccordement » ou « licence ».']);
        }

        $licence = $this->controlerLaLicence($requete, $maintenant);
        $poste = $this->posteRepository->findParInstallation($requete['installation_id']);

        if($poste === null || $poste->getMachine() !== $requete['machine']) {
            throw new RaccordementRefuse(Refus::POSTE_INCONNU);
        }

        if(!$poste->estActif()) {
            throw new RaccordementRefuse(Refus::POSTE_REVOQUE);
        }

        // Les trois contrôles qui disent la même chose sous trois angles : une mise à jour ne déplace pas un poste
        if($poste->getEntreprise()?->getCodeentreprise() !== strtoupper(trim($licence->codeentreprise))) {
            throw new RaccordementRefuse(Refus::ENTREPRISE_DIFFERENTE);
        }

        if($poste->getSite()?->getCode() !== strtoupper((string) $requete['site_code'])) {
            throw new RaccordementRefuse(Refus::SITE_DIFFERENT);
        }

        return $type === 'raccordement'
            ? $this->reemettreLeCode($poste, $licence)
            : $this->rafraichirLaLicence($poste, $licence);
    }

    /*
        - Le poste a perdu son code. On lui en rend un neuf et on RÉVOQUE l'ancien : un code perdu
          est un code qu'il faut considérer comme trouvé par quelqu'un d'autre. L'empreinte
          précédente disparaît, donc tout jeton demandé avec l'ancien badge est refusé.
        - La licence est rafraîchie au passage : le poste réinstallé peut très bien en avoir
          installé une plus récente entre-temps, et lui faire faire deux appels n'apporterait rien.
     *
     * @return array{statut: int, corps: array<string, mixed>}
     */
    private function reemettreLeCode(Poste $poste, Licence $licence): array
    {
        $codePoste = CodePoste::engendrer();

        $this->em->wrapInTransaction(function() use ($poste, $licence, $codePoste): void {
            $poste->setEmpreinteCode(CodePoste::empreinte($codePoste));

            if(!$licence->estAnterieureA($poste->getLicenceEmiseLe())) {
                $this->appliquerLaLicence($poste, $licence);
            }
        });

        $this->logger->info('Code de poste réémis : {installation}', ['installation' => $poste->getInstallationId()]);

        return ['statut' => 201, 'corps' => [
            'code_poste' => $codePoste,
            'ancien_code_revoque' => true,
            'poste' => ['id' => $poste->getId(), 'statut' => $poste->getStatut()->value],
            'site' => ['code' => $poste->getSite()?->getCode()],
        ]];
    }

    /*
        - Une nouvelle licence a été installée. Le code ne bouge pas : rien n'a été perdu.
        - Une licence émise AVANT celle déjà connue est refusée. Sans ce contrôle, réinstaller une
          vieille sauvegarde suffirait à rendre à un poste une formule ou une échéance qu'il n'a plus.
     *
     * @return array{statut: int, corps: array<string, mixed>}
     */
    private function rafraichirLaLicence(Poste $poste, Licence $licence): array
    {
        if($licence->estAnterieureA($poste->getLicenceEmiseLe())) {
            throw new RaccordementRefuse(Refus::LICENCE_PLUS_ANCIENNE);
        }

        $this->em->wrapInTransaction(function() use ($poste, $licence): void {
            $this->appliquerLaLicence($poste, $licence);
        });

        return ['statut' => 200, 'corps' => [
            'code_poste' => null,
            'formule' => $poste->getFormule()->value,
            'echeance' => $poste->getEcheance()?->format('Y-m-d'),
            'poste' => ['id' => $poste->getId(), 'statut' => $poste->getStatut()->value],
        ]];
    }

    /* --- Les pièces du flux ----------------------------------------------------------------- */

    /*
        - Les contrôles de la licence, dans l'ordre du contrat. L'ordre EST le contrat : c'est le
          motif du premier contrôle manqué que le poste affiche à l'exploitant.
        - 'machine' se vérifie ici parce qu'elle croise la licence et le corps de la requête :
          'LicenceVerifier' ne connaît que la licence.
     *
     * @param array<string, mixed> $requete
     */
    private function controlerLaLicence(array $requete, \DateTimeImmutable $maintenant): Licence
    {
        $licence = $this->licences->verifier((string) $requete['licence'], $maintenant);

        if($licence->machine !== $requete['machine']) {
            throw new RaccordementRefuse(Refus::MACHINE_DIFFERENTE);
        }

        return $licence;
    }

    /*
        - L'entreprise et son fondateur, dans le même geste : une entreprise sans compte pour
          l'ouvrir n'est qu'une ligne en base. C'est la règle de '/api/register', qui ne change pas,
          seulement de porte d'entrée.
        - 'contact1' est obligatoire sur l'entité et absent des licences émises avant le 07/12/2026.
          Le serveur ne peut ni l'inventer, ni créer la fiche sans : il refuse. Une entreprise DÉJÀ
          CONNUE, elle, s'en moque — elle a son contact —, et ce chemin ne la traverse pas.
     *
     * @param array{nom: string, prenom: string, email: string} $fondateur
     */
    private function creerEntreprise(Licence $licence, array $fondateur): Entreprise
    {
        if($licence->contactEntreprise === null) {
            throw new RaccordementRefuse(Refus::LICENCE_INCOMPLETE);
        }

        // L'adresse appartient à quelqu'un d'autre : on refuse plutôt que de rattacher. Deux entreprises ne partagent pas un compte, et le serveur n'a aucun moyen de deviner laquelle des deux a raison
        if($this->userRepository->findOneByEmail($fondateur['email']) !== null) {
            throw new RaccordementRefuse(Refus::CONTACT_INDISPONIBLE);
        }

        $entreprise = (new Entreprise())
            ->setNom($licence->nomEntreprise)
            ->setCodeentreprise($licence->codeentreprise)
            ->setContact1($licence->contactEntreprise);

        $this->em->persist($entreprise);

        $compte = (new User())
            ->setEmail($fondateur['email'])
            ->setNom($fondateur['nom'])
            ->setPrenom($fondateur['prenom'])
            ->setEntreprise($entreprise)
            ->setRole(Role::ADMIN)
            ->setFondateur(true); // 'UserGuard' interdit à un pair de le suspendre ou de le rétrograder

        /*
            - UN MOT DE PASSE QUE PERSONNE NE CONNAÎT. La colonne n'est pas nullable et le fondateur
              n'en a pas choisi : on en écrit un aléatoire, jamais communiqué, jamais utilisable. Il
              choisira le sien par le lien d'invitation.
            - Le rendre nullable aurait été l'autre voie, mais elle oblige à défendre partout
              ailleurs un compte « sans mot de passe » qui pourrait ouvrir une session.
        */
        $compte->setPassword($this->hasher->hashPassword($compte, CodePoste::engendrer()));

        $this->em->persist($compte);

        return $entreprise;
    }

    /*
        - LE CODE DU SITE APPARTIENT AU DESKTOP. Le serveur l'enregistre tel quel et ne le renomme
          JAMAIS : renommer casserait l'envoi au lieu de le réparer, puisque le poste continuerait de
          marquer ses pesées avec son code local et que la synchronisation les refuserait toutes.
        - Un code déjà pris est donc un refus, et c'est le Desktop qui en tire un nouveau.
        - Le setter de l'entité met le code en majuscules, et la synchronisation compare ensuite
          caractère pour caractère : le rapprochement se fait ici sur la forme normalisée, faute de
          quoi 'site7k3m9qxt' créerait un doublon de 'SITE7K3M9QXT'.
     *
     * @param array{code: string, libelle: string} $demande
     */
    private function resoudreSite(array $demande, Entreprise $entreprise): Site
    {
        $code = strtoupper(trim($demande['code']));
        $site = $this->siteRepository->findOneBy(['code' => $code]);

        if($site !== null) {
            if($site->getEntreprise() !== $entreprise) {
                throw new RaccordementRefuse(Refus::SITE_DEJA_PRIS);
            }

            // Le site est bien celui du client, mais un autre ordinateur l'occupe déjà. Le Desktop tire un nouveau code : deux postes actifs sur un même pont bascule rendraient l'origine d'une pesée indécidable
            if($this->posteRepository->findOneBy(['site' => $site, 'statut' => StatutPoste::ACTIF]) !== null) {
                throw new RaccordementRefuse(Refus::SITE_DEJA_PRIS);
            }

            return $site;
        }

        $site = (new Site())
            ->setCode($code)
            ->setLibellesite($demande['libelle'])
            ->setEntreprise($entreprise);

        $this->em->persist($site);

        // C'est la CRÉATION DU SITE qui engendre le compte machine, comme depuis le web. Le mot de passe rendu ici n'est transmis à personne : le poste s'authentifiera avec son code
        $this->compteMachine->creer($site);

        return $site;
    }

    /**
     * @param array<string, mixed> $requete
     */
    private function enregistrerPoste(array $requete, Licence $licence, Site $site, string $codePoste): Poste
    {
        $poste = (new Poste())
            ->setSite($site)
            ->setInstallationId((string) $requete['installation_id'])
            ->setMachine((string) $requete['machine'])
            ->setEmpreinteCode(CodePoste::empreinte($codePoste))
            ->setStatut(StatutPoste::ACTIF);

        $this->appliquerLaLicence($poste, $licence);

        $this->em->persist($poste);

        return $poste;
    }

    /* La photographie de la licence au moment où le poste l'annonce : numéro, formule, échéance. Elle ne se met à jour que par la route de mise à jour — le serveur n'a aucun autre moyen d'apprendre un renouvellement. */
    private function appliquerLaLicence(Poste $poste, Licence $licence): void
    {
        $poste
            ->setLicenceId($licence->id)
            ->setLicenceEmiseLe($licence->emiseLe)
            ->setFormule($licence->formule)
            ->setEcheance($licence->echeance);
    }

    /*
        - L'invitation du fondateur est le lot W05. Tant qu'elle n'est pas livrée, le serveur le DIT
          plutôt que de l'annoncer envoyée : un 'envoyee: true' sans courriel ferait attendre à
          l'exploitant un message qui n'arrive jamais.
        - Le compte fondateur, lui, existe bien dès maintenant. Il n'a aucun mot de passe utilisable.
     *
     * @return array<string, mixed>
     */
    private function invitation(): array
    {
        return ['envoyee' => false, 'destinataire' => null, 'expire_le' => null];
    }

    /* --- Lecture du corps ------------------------------------------------------------------- */

    /*
        - Les champs communs à toutes les routes, plus ceux que l'appelant exige. Un corps mal formé
          est refusé en 422 avec le CHEMIN de chaque champ fautif : le poste l'affiche tel quel, et
          l'exploitant sait quoi corriger sans appeler le support.
     *
     * @param array<string, mixed> $corps
     * @param list<string>         $exiges
     *
     * @return array<string, mixed>
     */
    private function lireLaRequete(array $corps, array $exiges): array
    {
        $champs = [];
        $requete = [];

        foreach(['licence', 'installation_id', 'machine'] as $cle) {
            $valeur = is_string($corps[$cle] ?? null) ? trim((string) $corps[$cle]) : '';

            if($valeur === '') {
                $champs[$cle] = 'Ce champ est obligatoire.';
            }

            $requete[$cle] = $valeur;
        }

        foreach($exiges as $chemin) {
            [$bloc, $cle] = array_pad(explode('.', $chemin, 2), 2, null);

            // Le bloc peut être absent, nul, ou n'être même pas un objet : un poste mal configuré envoie "site": null aussi bien qu'une chaîne
            $parent = $corps[$bloc] ?? null;
            $valeur = $cle === null ? $parent : (is_array($parent) ? ($parent[$cle] ?? null) : null);
            $valeur = is_string($valeur) ? trim($valeur) : '';

            if($valeur === '') {
                $champs[$chemin] = 'Ce champ est obligatoire.';
            } elseif($chemin === 'fondateur.email' && !filter_var($valeur, FILTER_VALIDATE_EMAIL)) {
                $champs[$chemin] = 'Cette adresse e-mail n\'est pas valide.';
            } elseif(in_array($chemin, ['site.libelle', 'fondateur.nom', 'fondateur.prenom'], true) && mb_strlen($valeur) < 2) {
                $champs[$chemin] = 'Ce champ doit contenir au moins 2 caractères.';
            } elseif($chemin === 'site.code' && (mb_strlen($valeur) < 2 || mb_strlen($valeur) > 50)) {
                $champs[$chemin] = 'Le code du pont bascule doit contenir de 2 à 50 caractères.';
            }

            if($cle === null) {
                $requete[$bloc] = $valeur;
            } else {
                $requete[$bloc][$cle] = $valeur;
            }
        }

        if($champs !== []) {
            throw RaccordementRefuse::champsInvalides($champs);
        }

        return $requete;
    }
}
