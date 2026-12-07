<?php

namespace App\Domain\Enum;

/*
    - L'état d'un poste raccordé. Deux valeurs suffisent : un poste sert ou ne sert plus.

    - Ne pas confondre avec le BLOCAGE D'UN PONT BASCULE ('StatutSite'), qui est une décision de
      l'entreprise et ne touche pas au poste : un site bloqué délivre quand même ses jetons, c'est
      la synchronisation qui refuse ses pesées. La révocation, elle, est une décision du siège et
      coupe le poste à la racine — il n'obtient plus de jeton du tout.
*/
enum StatutPoste: string
{
    case ACTIF = 'actif';
    case REVOQUE = 'revoque';

    public function libelle(): string
    {
        return match($this) {
            self::ACTIF => 'Actif',
            self::REVOQUE => 'Révoqué',
        };
    }
}
