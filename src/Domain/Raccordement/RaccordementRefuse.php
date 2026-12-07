<?php

namespace App\Domain\Raccordement;

/*
    - Le seul moyen de refuser un raccordement. Elle porte un 'Refus', c'est-à-dire un code stable
      et une phrase française, et le contrôleur n'a plus qu'à la rendre telle quelle.

    - Pourquoi une exception et pas une valeur de retour : les contrôles s'enchaînent sur six
      niveaux — signature, produit, formule, échéance, machine, entreprise — et chacun peut
      arrêter. Remonter un résultat à chaque étage noierait la logique sous des 'if' de transport.

    - Le premier refus gagne, et c'est tout l'intérêt de l'ordre des contrôles : un poste Basic doit
      lire « cette licence n'ouvre pas la synchronisation », pas « licence expirée ».
*/
final class RaccordementRefuse extends \RuntimeException
{
    /**
     * @param array<string, string> $champs Le détail d'un 'champs_invalides' : chemin du champ → message. Vide pour tous les autres motifs
     */
    public function __construct(
        public readonly Refus $refus,
        public readonly array $champs = []
    )
    {
        parent::__construct($refus->libelle());
    }

    /** @param array<string, string> $champs */
    public static function champsInvalides(array $champs): self
    {
        return new self(Refus::CHAMPS_INVALIDES, $champs);
    }

    /** @return array<string, mixed> Le corps de la réponse, au format du contrat */
    public function corps(): array
    {
        $corps = ['code' => $this->refus->value, 'message' => $this->getMessage()];

        if($this->champs !== []) {
            $corps['champs'] = $this->champs;
        }

        return $corps;
    }
}
