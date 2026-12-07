<?php

namespace App\Domain\Raccordement;

/*
    - Le badge permanent d'un poste, et l'empreinte que le serveur garde à sa place.

    - LE SERVEUR NE CONNAÎT JAMAIS LE CODE. Il en garde un SHA-256, sans sel, parce qu'il faut
      retrouver un poste à partir du seul code présenté : une empreinte salée obligerait à comparer
      ligne à ligne toute la table à chaque demande de jeton. Le code, lui, est tiré au hasard sur
      32 caractères, ce qui met la recherche exhaustive hors de portée et rend le sel sans objet.

    - Ce n'est pas un mot de passe : personne ne le tape, il vit dans le coffre de Windows. D'où
      l'alphabet sans caractères confondables — non pour le lire, mais pour qu'une lecture de
      dépannage au téléphone ne fabrique pas un faux négatif.
*/
final class CodePoste
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    private const LONGUEUR = 32;

    /** @return string le code en clair, à transmettre une seule fois : il ne sera plus jamais lisible */
    public static function engendrer(): string
    {
        $dernier = strlen(self::ALPHABET) - 1;
        $code = '';

        for($i = 0; $i < self::LONGUEUR; ++$i) {
            $code .= self::ALPHABET[random_int(0, $dernier)];
        }

        return $code;
    }

    public static function empreinte(string $code): string
    {
        return hash('sha256', trim($code));
    }
}
