<?php

namespace App\Tests\Raccordement;

use App\Domain\Enum\Formule;
use App\Domain\Enum\Role;
use App\Domain\Enum\StatutPoste;
use App\Entity\Entreprise;
use App\Entity\Poste;
use App\Entity\Site;
use App\Entity\User;
use App\Tests\InvariantTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/*
    - La réception du raccordement, éprouvée de bout en bout sur une base vierge : c'est le critère
      de W04, et c'est ce que la recette commune rejouera avec un vrai poste.

    - CE QUE CES CAS DÉFENDENT, dans l'ordre d'importance :

        · l'idempotence. Une réponse perdue sur un réseau de brousse est le cas NORMAL, pas
          l'exception : le poste réessaie, et il ne doit jamais en sortir deux entreprises, deux
          sites ou deux postes ;
        · le fait qu'une signature soit la seule chose qui ouvre. Licence fausse, licence d'un autre
          ordinateur, licence Basic, licence échue : quatre refus, quatre motifs distincts ;
        · le fait qu'un raccordement ne vole rien. Ni le code de site d'un voisin, ni le compte d'un
          client déjà installé.

    - Le CODE DE POSTE n'est lisible qu'une fois. Plusieurs cas le vérifient en le redemandant : le
      serveur n'en garde qu'une empreinte, il ne POURRAIT pas le redonner même s'il le voulait.
*/
final class RaccordementTest extends InvariantTestCase
{
    private const INSTALLATION = '3f6c2a5e-8d1b-4f7a-9c2e-1b2d3e4f5a6b';
    private const AUTRE_MACHINE = 'BDA78-58594-464B4-0AC91'; // Le second ordinateur du même client : autre disque, donc autre licence

    /* ---- Le premier raccordement -------------------------------------------------------------- */

    public function testUnPosteNeufPoseLEntrepriseLeSiteEtSonCompteMachine(): void
    {
        $this->raccorder();

        self::assertResponseStatusCodeSame(201);

        $reponse = $this->reponse();

        self::assertFalse($reponse['deja_raccorde']);
        self::assertSame('SITE7K3M9QXT', $reponse['site']['code']);
        self::assertSame(32, strlen((string) $reponse['code_poste']));

        $entreprise = $this->em->getRepository(Entreprise::class)->findOneBy(['codeentreprise' => 'CD3J89VWMP']);

        // Les trois champs obligatoires d'une entreprise viennent du bloc 'company' de la licence, pas de la requête : le poste n'a aucun moyen de nommer son client
        self::assertNotNull($entreprise);
        self::assertSame('Coopérative de Daloa', $entreprise->getNom());
        self::assertSame('0708091011', $entreprise->getContact1());

        $fondateur = $this->em->getRepository(User::class)->findOneBy(['email' => 'yao.koffi@coop.ci']);

        self::assertNotNull($fondateur);
        self::assertSame(Role::ADMIN, $fondateur->getRolePrincipal());
        self::assertTrue($fondateur->isFondateur());

        $site = $this->em->getRepository(Site::class)->findOneBy(['code' => 'SITE7K3M9QXT']);

        self::assertNotNull($site);
        self::assertSame($entreprise, $site->getEntreprise());

        // C'est la création du site qui engendre le compte machine, exactement comme depuis le web
        $compte = $this->em->getRepository(User::class)->findOneBy(['siteMachine' => $site]);

        self::assertNotNull($compte);
        self::assertSame(Role::SITE, $compte->getRolePrincipal());

        $poste = $this->em->getRepository(Poste::class)->findOneBy(['installationId' => self::INSTALLATION]);

        self::assertNotNull($poste);
        self::assertSame(Formule::PRO, $poste->getFormule());
        self::assertSame(StatutPoste::ACTIF, $poste->getStatut());
        self::assertSame('2027-12-04', $poste->getEcheance()?->format('Y-m-d'));

        // Le serveur ne garde QUE l'empreinte : le code en clair n'entre jamais en base
        self::assertSame(hash('sha256', (string) $reponse['code_poste']), $poste->getEmpreinteCode());
    }

    /*
        - LA PREUVE DE REJEU, celle que la recette demande. La coupure juste après l'écriture, dont
          le poste n'a jamais vu la réponse, est le cas normal sur un site mal connecté.
    */
    public function testLeRejeuNeCreeRienEtNeRedonnePasLeCode(): void
    {
        $this->raccorder();

        $premier = $this->reponse()['code_poste'];

        $this->raccorder();

        self::assertResponseStatusCodeSame(200);

        $reponse = $this->reponse();

        self::assertTrue($reponse['deja_raccorde']);
        self::assertNull($reponse['code_poste'], 'Le serveur n\'a que l\'empreinte : il ne peut pas redonner le code.');
        self::assertNotNull($premier);
        self::assertSame('CD3J89VWMP', $reponse['entreprise']['code']);
        self::assertSame('actif', $reponse['poste']['statut']);

        self::assertCount(1, $this->em->getRepository(Entreprise::class)->findAll());
        self::assertCount(1, $this->em->getRepository(Site::class)->findAll());
        self::assertCount(1, $this->em->getRepository(Poste::class)->findAll());
    }

    /*
        - Le deuxième pont bascule d'un même client. L'entreprise est RETROUVÉE par 'company.ref',
          et le bloc 'fondateur' est ignoré : sans cela, une adresse saisie sur un poste donnerait
          un compte administrateur chez un client déjà installé.
    */
    public function testUnSecondPontBasculeNeRecreePasLEntrepriseNiSonFondateur(): void
    {
        $this->raccorder();

        // Un second ordinateur a SA licence, émise pour SON disque : une licence lie un droit à une machine, pas à un parc
        $this->raccorder(
            licence: Licences::sw1(['id' => 'bbbb2222cccc', 'machine' => self::AUTRE_MACHINE]),
            installation: 'aaaaaaaa-0000-4000-8000-000000000002',
            site: ['code' => 'SITEQW88RTYU', 'libelle' => 'Pont bascule nord'],
            fondateur: ['nom' => 'Intrus', 'prenom' => 'Jean', 'email' => 'intrus@ailleurs.ci'],
            machine: self::AUTRE_MACHINE
        );

        self::assertResponseStatusCodeSame(201);
        self::assertCount(1, $this->em->getRepository(Entreprise::class)->findAll());
        self::assertCount(2, $this->em->getRepository(Site::class)->findAll());
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => 'intrus@ailleurs.ci']));
    }

    /* ---- Ce qui ferme la porte ---------------------------------------------------------------- */

    /** @return iterable<string, array{string, string}> */
    public static function licencesRefusees(): iterable
    {
        yield 'signature fabriquée ailleurs' => [
            Licences::sw1(secretB64: base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))),
            'licence_invalide',
        ];

        yield 'formule Basic' => [Licences::sw1(['plan' => 'basic']), 'formule_insuffisante'];
        yield 'licence sans formule' => [Licences::sw1(['plan' => null]), 'formule_insuffisante'];
        yield 'échéance dépassée' => [Licences::sw1(['expires' => '2020-01-01']), 'licence_expiree'];
        yield 'autre produit' => [Licences::sw1(['product' => 'SOCAF-AUTRE']), 'produit_inconnu'];
        yield 'autre ordinateur' => [Licences::sw1(['machine' => 'XXXXX-XXXXX-XXXXX-XXXXX']), 'machine_differente'];
        yield 'texte illisible' => ['pas-une-licence', 'licence_illisible'];
    }

    #[DataProvider('licencesRefusees')]
    public function testUneLicenceQuiNOuvrePasEstRefuseeAvecSonMotif(string $licence, string $attendu): void
    {
        $this->raccorder(licence: $licence);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($attendu, $this->reponse()['code']);

        // Le motif est fait pour être affiché tel quel à l'exploitant, en français
        self::assertNotSame('', (string) $this->reponse()['message']);
        self::assertCount(0, $this->em->getRepository(Poste::class)->findAll());
    }

    /*
        - L'ORDRE DES CONTRÔLES EST LE CONTRAT : c'est le motif du PREMIER contrôle manqué que le
          poste affiche. Une licence Basic ET échue doit dire « formule », pas « échéance », sinon
          l'exploitant appelle SOCAF pour un renouvellement qui ne réglera rien.
    */
    public function testLePremierRefusGagne(): void
    {
        $this->raccorder(licence: Licences::sw1(['plan' => 'basic', 'expires' => '2020-01-01']));

        self::assertSame('formule_insuffisante', $this->reponse()['code']);
    }

    public function testUnCodeDeSiteDejaPrisParUnAutreClientEstRefuse(): void
    {
        $voisin = $this->creerEntreprise('VOISIN');
        $this->creerSite($voisin, 'SITE7K3M9QXT');

        $this->raccorder();

        self::assertResponseStatusCodeSame(403);
        self::assertSame('site_deja_pris', $this->reponse()['code']);

        // Le refus ne dit jamais à qui appartient ce code : un refus ne sert pas à énumérer les clients
        self::assertStringNotContainsStringIgnoringCase('VOISIN', (string) $this->reponse()['message']);
        self::assertNull($this->em->getRepository(Entreprise::class)->findOneBy(['codeentreprise' => 'CD3J89VWMP']));
    }

    public function testUneAdresseDejaPriseAilleursEstRefusee(): void
    {
        $autre = $this->creerEntreprise('AUTRE');
        $this->creerUtilisateur($autre, Role::ADMIN, 'yao.koffi@coop.ci');

        $this->raccorder();

        self::assertResponseStatusCodeSame(403);
        self::assertSame('contact_indisponible', $this->reponse()['code']);
    }

    /*
        - 'contact1' est obligatoire sur une entreprise et absent des licences émises avant le
          07/12/2026. Le serveur ne peut ni l'inventer, ni créer la fiche sans.
    */
    public function testUneVieilleLicenceSansTelephoneNePeutPasCreerLEntreprise(): void
    {
        $this->raccorder(licence: Licences::sw1(['company' => ['ref' => 'CD3J89VWMP', 'name' => 'Coopérative de Daloa']]));

        self::assertResponseStatusCodeSame(403);
        self::assertSame('licence_incomplete', $this->reponse()['code']);
    }

    /* Une entreprise DÉJÀ CONNUE se moque de l'absence : elle a son contact, et ce chemin ne la traverse pas. */
    public function testLaMemeVieilleLicencePasseSurUneEntrepriseDejaConnue(): void
    {
        $this->raccorder();

        $this->raccorder(
            licence: Licences::sw1([
                'id' => 'cccc3333dddd',
                'machine' => self::AUTRE_MACHINE,
                'company' => ['ref' => 'CD3J89VWMP', 'name' => 'Coopérative de Daloa'],
            ]),
            installation: 'aaaaaaaa-0000-4000-8000-000000000003',
            site: ['code' => 'SITEZZ11AABB', 'libelle' => 'Pont bascule sud'],
            machine: self::AUTRE_MACHINE
        );

        self::assertResponseStatusCodeSame(201);
    }

    public function testUnCorpsIncompletDitQuelChampManque(): void
    {
        $this->client->request('POST', '/api/raccordement', [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
            'licence' => Licences::sw1(),
            'installation_id' => self::INSTALLATION,
            'machine' => Licences::MACHINE,
            'site' => ['code' => 'SITE7K3M9QXT'],
            'fondateur' => ['nom' => 'Koffi', 'prenom' => 'Yao', 'email' => 'pas-une-adresse'],
        ]));

        self::assertResponseStatusCodeSame(422);

        $champs = $this->reponse()['champs'];

        self::assertArrayHasKey('site.libelle', $champs);
        self::assertArrayHasKey('fondateur.email', $champs);
    }

    public function testUneLicenceDeRevendeurEstAcceptee(): void
    {
        $this->raccorder(licence: Licences::sw2());

        self::assertResponseStatusCodeSame(201);
    }

    public function testUneLicenceEmiseApresLaFinDuCertificatDuRevendeurEstRefusee(): void
    {
        $this->raccorder(licence: Licences::sw2(certificat: ['until' => '2026-01-01']));

        self::assertResponseStatusCodeSame(403);
        self::assertSame('revendeur_revoque', $this->reponse()['code']);
    }

    /* ---- La mise à jour d'un poste déjà raccordé ---------------------------------------------- */

    public function testUnPosteQuiAPerduSonCodeEnObtientUnNeufEtPerdLAncien(): void
    {
        $this->raccorder();

        $ancien = (string) $this->reponse()['code_poste'];

        $this->mettreAJour('raccordement');

        self::assertResponseStatusCodeSame(201);

        $reponse = $this->reponse();

        self::assertTrue($reponse['ancien_code_revoque']);
        self::assertNotSame($ancien, $reponse['code_poste']);

        // L'ancienne empreinte a disparu : un code perdu est un code qu'il faut considérer comme trouvé par quelqu'un d'autre
        $poste = $this->em->getRepository(Poste::class)->findOneBy(['installationId' => self::INSTALLATION]);

        self::assertNotNull($poste);
        self::assertSame(hash('sha256', (string) $reponse['code_poste']), $poste->getEmpreinteCode());
        self::assertCount(1, $this->em->getRepository(Poste::class)->findAll());
    }

    public function testUneNouvelleLicenceMetAJourLaFormuleSansToucherAuCode(): void
    {
        $this->raccorder();

        $this->mettreAJour('licence', Licences::sw1([
            'id' => 'aaaa1111bbbb',
            'plan' => 'cloud',
            'issued' => '2027-06-01',
            'expires' => '2028-12-04',
        ]));

        self::assertResponseStatusCodeSame(200);

        $reponse = $this->reponse();

        self::assertNull($reponse['code_poste'], 'Rien n\'a été perdu : le code ne bouge pas.');
        self::assertSame('cloud', $reponse['formule']);
        self::assertSame('2028-12-04', $reponse['echeance']);

        $this->em->clear();
        $poste = $this->em->getRepository(Poste::class)->findOneBy(['installationId' => self::INSTALLATION]);

        self::assertSame(Formule::CLOUD, $poste?->getFormule());
    }

    /* Une vieille sauvegarde réinstallée ne doit pas rendre au poste une formule qu'il n'a plus. */
    public function testUneLicencePlusAncienneEstRefusee(): void
    {
        $this->raccorder();

        $this->mettreAJour('licence', Licences::sw1(['id' => 'vieille00001', 'issued' => '2025-01-01']));

        self::assertResponseStatusCodeSame(403);
        self::assertSame('licence_plus_ancienne', $this->reponse()['code']);
    }

    public function testUneMiseAJourSurUneInstallationInconnueEstRefusee(): void
    {
        $this->mettreAJour('raccordement');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('poste_inconnu', $this->reponse()['code']);
    }

    /*
        - Les trois refus qui disent la même chose sous trois angles : UNE MISE À JOUR NE DÉPLACE
          PAS UN POSTE. Ni d'entreprise, ni de site, ni d'ordinateur.
    */
    public function testUneMiseAJourNeDeplaceNiLEntrepriseNiLeSite(): void
    {
        $this->raccorder();

        $this->mettreAJour('raccordement', Licences::sw1(['company' => ['ref' => 'AUTREREF99', 'name' => 'Autre', 'contact1' => '0700000000']]));

        self::assertSame('entreprise_differente', $this->reponse()['code']);

        $this->mettreAJour('raccordement', siteCode: 'SITEAUTRE999');

        self::assertSame('site_different', $this->reponse()['code']);
    }

    public function testUnPosteRevoqueNObtientPlusRien(): void
    {
        $this->raccorder();

        $poste = $this->em->getRepository(Poste::class)->findOneBy(['installationId' => self::INSTALLATION]);
        $poste?->setStatut(StatutPoste::REVOQUE);
        $this->em->flush();

        $this->mettreAJour('raccordement');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('poste_revoque', $this->reponse()['code']);
    }

    /* ---- Montage ------------------------------------------------------------------------------ */

    /**
     * @param array{code: string, libelle: string}|null       $site
     * @param array{nom: string, prenom: string, email: string}|null $fondateur
     */
    private function raccorder(
        ?string $licence = null,
        string $installation = self::INSTALLATION,
        ?array $site = null,
        ?array $fondateur = null,
        string $machine = Licences::MACHINE
    ): void
    {
        $this->poster('/api/raccordement', [
            'licence' => $licence ?? Licences::sw1(),
            'installation_id' => $installation,
            'machine' => $machine,
            'site' => $site ?? ['code' => 'SITE7K3M9QXT', 'libelle' => 'Site principal'],
            'fondateur' => $fondateur ?? ['nom' => 'Koffi', 'prenom' => 'Yao', 'email' => 'yao.koffi@coop.ci'],
        ]);
    }

    private function mettreAJour(string $type, ?string $licence = null, string $siteCode = 'SITE7K3M9QXT'): void
    {
        $this->poster('/api/raccordement/mise-a-jour', [
            'type' => $type,
            'licence' => $licence ?? Licences::sw1(),
            'installation_id' => self::INSTALLATION,
            'machine' => Licences::MACHINE,
            'site_code' => $siteCode,
        ]);
    }

    /** @param array<string, mixed> $corps */
    private function poster(string $uri, array $corps): void
    {
        // Pas de jeton, et c'est tout l'objet de ces routes : un poste neuf n'a aucune identité à présenter
        $this->client->request('POST', $uri, [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($corps, JSON_THROW_ON_ERROR));

        $this->em->clear(); // La requête a écrit par un autre EntityManager : ce qui est en mémoire ici est périmé
    }
}
