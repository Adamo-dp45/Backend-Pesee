<?php

namespace App\Domain\Licence;

use App\Domain\Enum\Formule;

/*
    - Le contenu d'une licence dont la SIGNATURE A DÉJÀ ÉTÉ VÉRIFIÉE. Fabriquer cet objet autrement
      que par 'LicenceVerifier' reviendrait à croire le poste sur parole : c'est pour ça qu'il n'a
      ni setter, ni constructeur public utile ailleurs.

    - Le bloc 'company' porte EXACTEMENT les trois champs qu'une entreprise exige côté serveur
      ('codeentreprise', 'nom', 'contact1'). C'est ce qui permet de créer un client sans rien
      demander au poste, donc sans qu'une saisie à la barrière puisse décider du nom d'une
      entreprise.

    - 'contact1' est facultatif ICI et obligatoire sur l'entité : les licences émises avant le
      07/12/2026 ne le portent pas. Une entreprise déjà connue s'en moque — elle a son contact —,
      une création échoue. Voir 'RaccordementService'.
*/
final class Licence
{
    /**
     * @param string      $id        Identifiant de la licence. Il change à chaque réémission : c'est lui qui dit qu'un poste a changé de titre
     * @param ?string     $revendeur Le nom porté par le certificat d'une licence 'SW2', 'null' pour une 'SW1' signée par SOCAF
     */
    public function __construct(
        public readonly string $id,
        public readonly string $produit,
        public readonly Formule $formule,
        public readonly string $machine,
        public readonly string $codeentreprise,
        public readonly string $nomEntreprise,
        public readonly ?string $contactEntreprise,
        public readonly \DateTimeImmutable $emiseLe,
        public readonly ?\DateTimeImmutable $echeance, // 'null' = illimitée, et non échue
        public readonly ?string $revendeur = null
    )
    {
    }

    /* L'échéance se compare à la DATE du serveur, pas à l'instant : une licence qui finit aujourd'hui vaut toute la journée, où que soit le poste. */
    public function estEchue(\DateTimeImmutable $maintenant): bool
    {
        return $this->echeance !== null && $this->echeance->format('Y-m-d') < $maintenant->format('Y-m-d');
    }

    /* Plus ancienne que celle déjà enregistrée : c'est une vieille sauvegarde réinstallée, pas un renouvellement. La laisser passer rendrait au poste une formule ou une échéance qu'il n'a plus. */
    public function estAnterieureA(?\DateTimeImmutable $emission): bool
    {
        return $emission !== null && $this->emiseLe->format('Y-m-d') < $emission->format('Y-m-d');
    }
}
