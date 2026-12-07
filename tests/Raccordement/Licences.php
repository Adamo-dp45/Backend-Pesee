<?php

namespace App\Tests\Raccordement;

/*
    - Fabrique des licences signées pour la suite de tests. C'est le PENDANT de 'LicenceVerifier' :
      ce que la plateforme de licence fait en Python, écrit ici en PHP, pour que les cas puissent
      produire aussi bien une licence valable qu'une licence fausse.

    - LA CLÉ PRIVÉE EST EN CLAIR, et c'est délibéré : elle appartient à une paire engendrée pour
      cette suite, sa publique est dans '.env.test', et elle ne signe aucun titre réel. Dépendre du
      titre de recette (lot L02) rendrait ces cas injouables tant qu'il n'est pas livré — or ce sont
      eux qui disent si la route marche.

    - LE FORMAT EST CELUI DU DESKTOP, repris de 'socaf_weigh/shared/licensing/token.py' :
      base64url SANS remplissage, JSON canonique à clés triées et sans espaces, texte signé
      'SW1.<corps>' ou 'SW2.<corps>', et 'CERT.<cert>' pour le certificat d'un revendeur. Le moindre
      écart — une clé dans le désordre, un espace après les deux-points — produirait une signature
      que le serveur refuse, et on croirait à un défaut du serveur.
*/
final class Licences
{
    public const SECRET_B64 = 'rKMltlzjJpe7aTyD8L2vIsTG+L5MEWbUjl1PUaJM6ADU/DlCNDwFssb9FPb6vXXw7lf1ZiSN9Djs00RmQpdQKA==';

    public const MACHINE = 'ADA78-58594-464B4-0AC90';

    /**
     * Une licence SW1 valable, dont chaque champ peut être écrasé par le cas de test.
     *
     * @param array<string, mixed> $remplacements
     */
    public static function sw1(array $remplacements = [], ?string $secretB64 = null): string
    {
        $corps = array_replace(self::contenu(), $remplacements);

        // 'null' n'écrase pas, il RETIRE : c'est ainsi qu'un cas éprouve une licence sans 'contact1' ou sans échéance
        $corps = array_filter($corps, static fn(mixed $valeur) => $valeur !== null);

        if(isset($remplacements['company']) && is_array($remplacements['company'])) {
            $corps['company'] = array_filter($remplacements['company'], static fn(mixed $v) => $v !== null);
        }

        $texte = self::b64(self::canonique($corps));

        return 'SW1.' . $texte . '.' . self::b64(self::signer('SW1.' . $texte, $secretB64 ?? self::SECRET_B64));
    }

    /**
     * Une licence SW2, signée par un revendeur dont le certificat est signé par la racine.
     *
     * @param array<string, mixed> $remplacements
     * @param array<string, mixed> $certificat    Ce que porte le certificat : 'id', 'reseller', 'until'
     */
    public static function sw2(array $remplacements = [], array $certificat = []): string
    {
        $paire = sodium_crypto_sign_keypair();

        $cert = array_replace([
            'id' => 'REV-001',
            'reseller' => 'Revendeur de test',
            'pub' => base64_encode(sodium_crypto_sign_publickey($paire)),
            'until' => '2030-01-01',
        ], $certificat);

        $certTexte = self::b64(self::canonique($cert));
        $certSig = self::b64(self::signer('CERT.' . $certTexte, self::SECRET_B64));

        $corps = array_filter(array_replace(self::contenu(), $remplacements), static fn(mixed $v) => $v !== null);
        $texte = self::b64(self::canonique($corps));
        $sig = self::b64(sodium_crypto_sign_detached('SW2.' . $texte, sodium_crypto_sign_secretkey($paire)));

        return 'SW2.' . $texte . '.' . $sig . '.' . $certTexte . '.' . $certSig;
    }

    /** Le contenu arrêté avec le Desktop, dans sa forme du 07/12/2026. */
    /** @return array<string, mixed> */
    public static function contenu(): array
    {
        return [
            'v' => 1,
            'id' => '689633f1a029',
            'product' => 'SOCAF-WEIGH-AGRI',
            'plan' => 'pro',
            'company' => ['ref' => 'CD3J89VWMP', 'name' => 'Coopérative de Daloa', 'contact1' => '0708091011'],
            'machine' => self::MACHINE,
            'issued' => '2026-12-04',
            'expires' => '2027-12-04',
        ];
    }

    /* JSON canonique : clés triées, pas d'espace, non-ASCII échappé. Le pendant exact de 'json.dumps(sort_keys=True, separators=(",", ":"))'. */
    /** @param array<string, mixed> $corps */
    private static function canonique(array $corps): string
    {
        ksort($corps);

        foreach($corps as $cle => $valeur) {
            if(is_array($valeur)) {
                ksort($valeur);
                $corps[$cle] = $valeur;
            }
        }

        return (string) json_encode($corps, JSON_UNESCAPED_SLASHES); // Sans 'UNESCAPED_UNICODE' : Python échappe les accents par défaut
    }

    private static function signer(string $texte, string $secretB64): string
    {
        return sodium_crypto_sign_detached($texte, (string) base64_decode($secretB64, true));
    }

    private static function b64(string $brut): string
    {
        return rtrim(strtr(base64_encode($brut), '+/', '-_'), '=');
    }
}
