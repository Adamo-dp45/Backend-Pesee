<?php

namespace App\Domain\Enum;

/*
    - La formule souscrite par le client, lue dans la licence signée et jamais dans la requête : un
      poste qui annoncerait « je suis Pro » ne serait pas cru.

    - Elle ne vit PAS dans 'Droits::TABLE', qui croise rôle et ressource. La formule est une autre
      question : elle dit ce que l'entreprise a payé, pas ce qu'une personne a le droit de faire.
      Les deux se superposent — en Pro, un administrateur reste administrateur, mais son entreprise
      n'ouvre que la liste des pesées.

    - Une licence SANS formule est une Basic. La règle vaut rétroactivement : tout ce qui a été émis
      avant que 'plan' n'existe reste valable pour la pesée locale, et aucune de ces licences
      n'ouvre la synchronisation.
*/
enum Formule: string
{
    case BASIC = 'basic'; // Pesée locale seulement : le serveur n'est jamais contacté
    case PRO = 'pro';     // Pesée, synchronisation, et la liste des pesées en lecture seule sur le web
    case CLOUD = 'cloud'; // Tout MyWebPesée, selon le rôle et le site

    public function libelle(): string
    {
        return match($this) {
            self::BASIC => 'Basic',
            self::PRO => 'Pro',
            self::CLOUD => 'Cloud',
        };
    }

    /* Le seul droit que la formule ouvre côté serveur : envoyer ses pesées. Il est vérifié au raccordement, puis à CHAQUE délivrance de jeton — un déclassement mord donc au plus tard une heure après la décision. */
    public function ouvreLaSynchronisation(): bool
    {
        return $this === self::PRO || $this === self::CLOUD;
    }

    /* Ce que porte une licence sans 'plan', ou avec un 'plan' qu'on ne connaît pas : la formule la plus pauvre, jamais la plus riche. */
    public static function depuis(mixed $valeur): self
    {
        return is_string($valeur) ? (self::tryFrom(strtolower(trim($valeur))) ?? self::BASIC) : self::BASIC;
    }
}
