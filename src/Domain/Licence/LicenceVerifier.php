<?php

namespace App\Domain\Licence;

use App\Domain\Enum\Formule;
use App\Domain\Raccordement\RaccordementRefuse;
use App\Domain\Raccordement\Refus;

/*
    - Vérifie une licence signée et rend son contenu. C'est le seul endroit du serveur qui touche à
      de la cryptographie, et il ne fait qu'UNE chose : vérifier. Il ne signe rien, et le serveur ne
      détient aucune clé privée — il n'en a pas besoin.

    - LA CLÉ PUBLIQUE VIENT DE LA CONFIGURATION, JAMAIS DE LA REQUÊTE. C'est ce qui rend l'ensemble
      sûr alors que le poste fournit lui-même le texte ET sa signature : pour fabriquer une
      signature valable sur un contenu modifié, il faudrait la clé privée de SOCAF.

    - Deux formats, décrits par le Desktop et repris ici à l'identique :

        · 'SW1.<corps>.<signature>' — signée par la clé racine de SOCAF ;
        · 'SW2.<corps>.<signature>.<cert>.<signature du cert>' — signée par un revendeur, dont la
          clé publique est portée par un certificat signé, lui, par la racine. Le serveur n'a donc
          jamais à connaître les revendeurs un par un.

      Le corps est le base64url, SANS REMPLISSAGE, d'un JSON canonique à clés triées. Le texte signé
      est 'SW1.<corps>' / 'SW2.<corps>' pour une licence et 'CERT.<cert>' pour un certificat.

    - ON NE RECOMPOSE JAMAIS LE JSON pour vérifier. La signature porte sur le texte reçu, caractère
      pour caractère ; le recanoniser côté PHP — ordre des clés, échappement des accents, flottants —
      finirait par produire un octet différent de celui qu'a signé Python, et la licence d'un vrai
      client serait refusée sans que rien ne cloche.
*/
class LicenceVerifier
{
    private const PRODUIT = 'SOCAF-WEIGH-AGRI';

    /** @param list<string> $revendeursRevoques Les identifiants de certificat qui ne valent plus. Vide tant que le CRM ne sait pas révoquer */
    public function __construct(
        private string $clePubliqueB64,
        private array $revendeursRevoques = []
    )
    {
    }

    /*
        - L'ordre des contrôles EST le contrat : c'est le motif du premier contrôle manqué que le
          poste affiche. Un poste Basic doit lire « cette licence n'ouvre pas la synchronisation »,
          et non « licence expirée », même si les deux sont vrais.
        - 'machine' n'est pas vérifiée ici mais par l'appelant : elle se compare au corps de la
          requête, que ce service n'a pas à connaître.
    */
    public function verifier(string $texte, \DateTimeImmutable $maintenant): Licence
    {
        $parts = explode('.', (string) preg_replace('/\s+/', '', $texte)); // Un .lic recopié depuis un e-mail traîne des espaces et des retours à la ligne

        $corps = match(true) {
            $parts[0] === 'SW1' && count($parts) === 3 => $this->verifierSw1($parts),
            $parts[0] === 'SW2' && count($parts) === 5 => $this->verifierSw2($parts),
            default => throw new RaccordementRefuse(Refus::LICENCE_ILLISIBLE),
        };

        if(($corps['product'] ?? null) !== self::PRODUIT) {
            throw new RaccordementRefuse(Refus::PRODUIT_INCONNU);
        }

        $formule = Formule::depuis($corps['plan'] ?? null);

        if(!$formule->ouvreLaSynchronisation()) {
            throw new RaccordementRefuse(Refus::FORMULE_INSUFFISANTE);
        }

        $echeance = $this->date($corps['expires'] ?? null); // Absente : illimitée, et non échue

        $licence = new Licence(
            id: $this->texte($corps, 'id') ?? throw new RaccordementRefuse(Refus::LICENCE_ILLISIBLE),
            produit: self::PRODUIT,
            formule: $formule,
            machine: $this->texte($corps, 'machine') ?? throw new RaccordementRefuse(Refus::LICENCE_ILLISIBLE),
            codeentreprise: $this->texteDe($corps['company'] ?? null, 'ref') ?? throw new RaccordementRefuse(Refus::LICENCE_ILLISIBLE),
            nomEntreprise: $this->texteDe($corps['company'] ?? null, 'name') ?? throw new RaccordementRefuse(Refus::LICENCE_ILLISIBLE),
            contactEntreprise: $this->texteDe($corps['company'] ?? null, 'contact1'),
            emiseLe: $this->date($corps['issued'] ?? null) ?? throw new RaccordementRefuse(Refus::LICENCE_ILLISIBLE),
            echeance: $echeance,
            revendeur: $this->texte($corps, 'reseller'),
        );

        if($licence->estEchue($maintenant)) {
            throw new RaccordementRefuse(Refus::LICENCE_EXPIREE);
        }

        return $licence;
    }

    /**
     * @param list<string> $parts
     *
     * @return array<string, mixed>
     */
    private function verifierSw1(array $parts): array
    {
        $this->controlerSignature($this->clePublique($this->clePubliqueB64), $parts[2], 'SW1.' . $parts[1]);

        return $this->json($parts[1]);
    }

    /*
        - Deux signatures à vérifier, et dans CET ordre : le certificat d'abord, par la clé racine,
          la licence ensuite, par la clé que ce certificat porte. L'inverse reviendrait à faire
          confiance à une clé publique fournie par le poste lui-même.
        - Le certificat a une fin de validité. On la compare à la DATE D'ÉMISSION de la licence, pas
          à aujourd'hui : une licence régulièrement émise ne doit pas cesser de valoir le jour où le
          contrat du revendeur se termine, sinon tout son parc tomberait d'un coup.
     *
     * @param list<string> $parts
     *
     * @return array<string, mixed>
     */
    private function verifierSw2(array $parts): array
    {
        $this->controlerSignature($this->clePublique($this->clePubliqueB64), $parts[4], 'CERT.' . $parts[3]);

        $cert = $this->json($parts[3]);

        if(in_array($this->texte($cert, 'id'), $this->revendeursRevoques, true)) {
            throw new RaccordementRefuse(Refus::REVENDEUR_REVOQUE);
        }

        $this->controlerSignature($this->clePublique($this->texte($cert, 'pub') ?? ''), $parts[2], 'SW2.' . $parts[1]);

        $corps = $this->json($parts[1]);

        $finDuCertificat = $this->date($cert['until'] ?? null);
        $emiseLe = $this->date($corps['issued'] ?? null) ?? throw new RaccordementRefuse(Refus::LICENCE_ILLISIBLE);

        if($finDuCertificat !== null && $emiseLe > $finDuCertificat) {
            throw new RaccordementRefuse(Refus::REVENDEUR_REVOQUE);
        }

        $corps['reseller'] = $cert['reseller'] ?? null;

        return $corps;
    }

    private function controlerSignature(string $clePublique, string $signature, string $texteSigne): void
    {
        $brute = $this->base64url($signature);

        if($brute === null || strlen($brute) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RaccordementRefuse(Refus::LICENCE_INVALIDE);
        }

        if(!sodium_crypto_sign_verify_detached($brute, $texteSigne, $clePublique)) {
            throw new RaccordementRefuse(Refus::LICENCE_INVALIDE);
        }
    }

    /* La clé est en base64 ORDINAIRE, pas en base64url : c'est ce que produit la plateforme de licence, et c'est sous cette forme qu'elle est en configuration. */
    private function clePublique(string $b64): string
    {
        $brute = base64_decode(trim($b64), true);

        if($brute === false || strlen($brute) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RaccordementRefuse(Refus::LICENCE_INVALIDE);
        }

        return $brute;
    }

    /** @return array<string, mixed> */
    private function json(string $part): array
    {
        $brute = $this->base64url($part);

        if($brute === null) {
            throw new RaccordementRefuse(Refus::LICENCE_ILLISIBLE);
        }

        $corps = json_decode($brute, true);

        if(!is_array($corps)) {
            throw new RaccordementRefuse(Refus::LICENCE_ILLISIBLE);
        }

        return $corps;
    }

    /* Base64url sans remplissage, celui de 'base64.urlsafe_b64encode(...).rstrip("=")'. Le remplissage est remis avant de décoder, sinon PHP refuse. */
    private function base64url(string $texte): ?string
    {
        $brute = base64_decode(strtr($texte, '-_', '+/') . str_repeat('=', (4 - strlen($texte) % 4) % 4), true);

        return $brute === false ? null : $brute;
    }

    /** @param array<string, mixed> $corps */
    private function texte(array $corps, string $cle): ?string
    {
        $valeur = $corps[$cle] ?? null;

        return is_string($valeur) && trim($valeur) !== '' ? trim($valeur) : null;
    }

    private function texteDe(mixed $bloc, string $cle): ?string
    {
        return is_array($bloc) ? $this->texte($bloc, $cle) : null;
    }

    private function date(mixed $valeur): ?\DateTimeImmutable
    {
        if(!is_string($valeur) || trim($valeur) === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($valeur));

        return $date === false ? null : $date;
    }
}
