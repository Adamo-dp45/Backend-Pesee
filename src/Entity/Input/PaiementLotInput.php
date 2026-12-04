<?php

namespace App\Entity\Input;

use App\Domain\Enum\ModeReglement;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/*
    - PLUSIEURS PESÉES D'UN MÊME PLANTEUR, EN UN GESTE. Au guichet, un planteur se présente avec
      trois tickets : les régler un par un, c'est trois fois l'écran et trois fois le risque d'en
      oublier un.

    - DEUX LISTES, ET NON UNE LISTE PLUS UNE PART. La part ne se choisit pas pour tout le lot : un
      planteur réclame le transport d'une pesée et la récolte d'une autre, parce qu'il a avancé le
      carburant du dernier voyage mais que la récolte d'avant-hier est déjà pesée. Une part unique
      obligeait à faire deux versements là où le guichet n'en voit qu'un.

    - CE QU'ON NOMME EST CE QU'ON PAIE, EN ENTIER. Aucun montant ne se saisit : une pesée citée
      dans 'recolteIds' voit toute sa récolte réglée, une pesée citée dans 'transportIds' tout son
      transport. Une pesée peut figurer dans les deux. Il n'y a donc pas de répartition à décider —
      ni ici, ni à l'écran, ni dans la tête de l'opérateur — et aucune façon de se tromper d'un franc.

    - PAS DE NUMÉRO DE DESTINATAIRE : un versement groupé se règle en espèces ou par chèque. Trois
      envois mobiles sous une seule transaction, dont le deuxième échoue, laisseraient un lot à
      moitié parti — le service le refuse, et ce champ absent dit la même chose à la lecture.
*/
final class PaiementLotInput
{
    /**
     * Les pesées dont on règle la RÉCOLTE, en entier.
     *
     * @var list<int>
     */
    #[Assert\Count(max: 50, maxMessage: 'Pas plus de {{ limit }} pesées par part : au-delà, la liste ne se vérifie plus à l\'œil.')]
    #[Assert\All([new Assert\Positive(message: 'Identifiant de pesée invalide')])]
    #[Groups(['write:Paiement:lot'])]
    public array $recolteIds = [];

    /**
     * Les pesées dont on règle le TRANSPORT, en entier.
     *
     * @var list<int>
     */
    #[Assert\Count(max: 50, maxMessage: 'Pas plus de {{ limit }} pesées par part : au-delà, la liste ne se vérifie plus à l\'œil.')]
    #[Assert\All([new Assert\Positive(message: 'Identifiant de pesée invalide')])]
    #[Groups(['write:Paiement:lot'])]
    public array $transportIds = [];

    #[Assert\NotNull(message: 'Le mode de règlement est obligatoire')]
    #[Assert\Choice(callback: [ModeReglement::class, 'toutes'], message: 'Ce mode de règlement n\'est pas ouvert.')]
    #[Groups(['write:Paiement:lot'])]
    public ?ModeReglement $modeReglement = null;

    #[Assert\Length(max: 50)]
    #[Groups(['write:Paiement:lot'])]
    public ?string $numeroCheque = null;

    /*
        - LES DEUX LISTES NE PEUVENT PAS ÊTRE VIDES ENSEMBLE, et le refus tombe ici plutôt que dans
          le service : c'est une saisie incomplète, pas une règle de caisse.

        - LE PRÉFIXE 'has' N'EST PAS DU STYLE, C'EST UNE CONDITION : le validateur refuse une
          contrainte posée sur une méthode qui ne commence pas par 'get', 'is' ou 'has', et il le
          dit en 500 à la première requête. Même famille que les groupes de sérialisation, qui
          eux sont ignorés en silence.
    */
    #[Assert\IsTrue(message: 'Choisissez au moins une récolte ou un transport à régler')]
    public function hasQuelqueChoseARegler(): bool
    {
        return $this->recolteIds !== [] || $this->transportIds !== [];
    }
}
