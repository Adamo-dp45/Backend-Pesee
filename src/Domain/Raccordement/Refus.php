<?php

namespace App\Domain\Raccordement;

/*
    - Les motifs de refus du raccordement, tels que le contrat les nomme. Le 'code' est lu par le
      logiciel de pesée, le libellé est AFFICHÉ TEL QUEL à l'exploitant, dans « Paramètres ›
      Synchronisation ». D'où deux règles :

        · le code ne change jamais, même si le libellé est réécrit. C'est une clé, pas une phrase ;
        · le libellé est en français, pour quelqu'un qui tient une barrière, pas pour un technicien.
          Ni nom de classe, ni code HTTP, ni « contactez l'administrateur système ».

    - AUCUN libellé ne dit si une entreprise ou un site existe déjà côté serveur. Un refus ne doit
      pas servir à énumérer les clients : 'site_deja_pris' et 'contact_indisponible' parlent donc de
      ce que le poste a envoyé, jamais de ce que le serveur a trouvé.

    - Le statut HTTP est porté ici et pas au point d'appel, pour qu'un même motif ne réponde pas 403
      à un endroit et 422 à un autre.
*/
enum Refus: string
{
    /* --- La licence, dans l'ordre où le serveur la contrôle ------------------------------- */
    case LICENCE_ILLISIBLE = 'licence_illisible';
    case LICENCE_INVALIDE = 'licence_invalide';
    case REVENDEUR_REVOQUE = 'revendeur_revoque';
    case PRODUIT_INCONNU = 'produit_inconnu';
    case FORMULE_INSUFFISANTE = 'formule_insuffisante';
    case LICENCE_EXPIREE = 'licence_expiree';
    case MACHINE_DIFFERENTE = 'machine_differente';
    case LICENCE_DEJA_UTILISEE = 'licence_deja_utilisee';

    /* --- Ce que le poste demande à créer --------------------------------------------------- */
    case LICENCE_INCOMPLETE = 'licence_incomplete';
    case SITE_DEJA_PRIS = 'site_deja_pris';
    case CONTACT_INDISPONIBLE = 'contact_indisponible';
    case CHAMPS_INVALIDES = 'champs_invalides';

    /* --- La mise à jour d'un poste déjà raccordé ------------------------------------------- */
    case POSTE_INCONNU = 'poste_inconnu';
    case POSTE_REVOQUE = 'poste_revoque';
    case ENTREPRISE_DIFFERENTE = 'entreprise_differente';
    case SITE_DIFFERENT = 'site_different';
    case LICENCE_PLUS_ANCIENNE = 'licence_plus_ancienne';

    /* --- La délivrance d'un jeton ----------------------------------------------------------- */
    case CODE_INCONNU = 'code_inconnu';

    public function libelle(): string
    {
        return match($this) {
            self::LICENCE_ILLISIBLE => 'Cette licence est illisible. Réinstallez le fichier reçu de SOCAF.',
            self::LICENCE_INVALIDE => 'La signature de cette licence est incorrecte. Elle n\'a pas été émise par SOCAF.',
            self::REVENDEUR_REVOQUE => 'Le revendeur qui a émis cette licence n\'est plus autorisé. Contactez SOCAF.',
            self::PRODUIT_INCONNU => 'Cette licence ne concerne pas SocafWeigh.',
            self::FORMULE_INSUFFISANTE => 'Cette licence n\'ouvre pas la synchronisation. Il faut une formule Pro ou Cloud.',
            self::LICENCE_EXPIREE => 'Cette licence est arrivée à échéance. Contactez SOCAF pour la renouveler.',
            self::MACHINE_DIFFERENTE => 'Cette licence a été émise pour un autre ordinateur.',
            self::LICENCE_DEJA_UTILISEE => 'Cette licence est déjà celle d\'un autre poste en service.',
            self::LICENCE_INCOMPLETE => 'Cette licence ne porte pas le téléphone de l\'entreprise. Demandez à SOCAF de la réémettre.',
            self::SITE_DEJA_PRIS => 'Ce code de pont bascule est déjà utilisé.',
            self::CONTACT_INDISPONIBLE => 'Cette adresse e-mail est déjà celle d\'un autre compte.',
            self::CHAMPS_INVALIDES => 'Champs invalides.',
            self::POSTE_INCONNU => 'Ce poste n\'est pas raccordé à MyWebPesée.',
            self::POSTE_REVOQUE => 'Ce poste a été révoqué : contactez le siège.',
            self::ENTREPRISE_DIFFERENTE => 'Cette licence appartient à une autre entreprise que celle de ce poste.',
            self::SITE_DIFFERENT => 'Ce pont bascule n\'est pas celui pour lequel ce poste est enregistré.',
            self::LICENCE_PLUS_ANCIENNE => 'Cette licence est plus ancienne que celle déjà enregistrée pour ce poste.',
            self::CODE_INCONNU => 'Ce poste n\'est plus reconnu. Il doit se raccorder de nouveau.',
        };
    }

    public function statut(): int
    {
        // Seul le corps mal formé est un 422 : tout le reste est un refus métier, pas une erreur de syntaxe
        return $this === self::CHAMPS_INVALIDES ? 422 : 403;
    }
}
