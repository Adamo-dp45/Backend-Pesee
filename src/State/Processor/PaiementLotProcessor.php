<?php

namespace App\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Domain\Enum\ModeReglement;
use App\Domain\Service\Caisse\PaiementService;
use App\Entity\Input\PaiementLotInput;
use App\Entity\Operation as Pesee;
use App\Entity\Output\PaiementLotOutput;
use App\Entity\User;
use App\Repository\OperationRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/*
    - LE VERSEMENT GROUPÉ : plusieurs pesées d'un même planteur, réglées en un geste, et la PART
      choisie pesée par pesée. La règle vit dans 'PaiementService::initierLot()', qui seul sait
      borner, débiter et confirmer ; ce processor ne fait que traduire deux listes d'identifiants
      en lignes, et vérifier qu'on a le droit de voir chacune.

    - LES DEUX LISTES SE RECOUPENT SANS SE CONTREDIRE : une pesée citée des deux côtés voit sa
      récolte ET son transport réglés. On les fusionne donc par identifiant plutôt que de les
      traiter l'une après l'autre — deux lignes pour la même pesée en auraient fait deux versements,
      dont le second borné à zéro.

    - LE PÉRIMÈTRE SE CONTRÔLE ICI, pesée par pesée, et pas seulement par le voter : celui-ci ne
      voit que le type 'Paiement', pas les pesées visées, qui arrivent par identifiant dans le
      corps de la requête. Sans ce contrôle, une liste d'identifiants devinés permettrait de payer
      sur la caisse d'un voisin.

    - 404 ET NON 403 sur une pesée qu'on n'a pas le droit de voir : on ne révèle pas qu'elle existe
      ailleurs. Et le message ne nomme pas laquelle — l'énumérer reviendrait au même.
*/

/**
 * @implements ProcessorInterface<PaiementLotInput, PaiementLotOutput>
 */
final class PaiementLotProcessor implements ProcessorInterface
{
    public function __construct(
        private PaiementService $paiements,
        private OperationRepository $operations,
        private Security $security
    )
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): PaiementLotOutput
    {
        $auteur = $this->security->getUser();

        if(!$auteur instanceof User) {
            throw new AccessDeniedHttpException('Authentification requise.');
        }

        /* L'ordre de la saisie est conservé : la première part citée fixe la place de sa pesée dans le lot. */
        $parts = [];

        foreach(['recolte' => $data->recolteIds, 'transport' => $data->transportIds] as $part => $ids) {
            foreach(array_unique($ids) as $id) {
                $parts[(int) $id] ??= ['recolte' => false, 'transport' => false];
                $parts[(int) $id][$part] = true;
            }
        }

        $lignes = [];

        foreach($parts as $id => $choisies) {
            $pesee = $this->operations->find($id);

            if(!$pesee instanceof Pesee || !$this->security->isGranted('VOIR', $pesee)) {
                throw new NotFoundHttpException('Une des pesées choisies est introuvable.');
            }

            $lignes[] = ['pesee' => $pesee] + $choisies;
        }

        $paiements = $this->paiements->initierLot(
            $lignes,
            $data->modeReglement ?? ModeReglement::ESPECES, // La validation l'exige déjà ; ce repli n'est là que pour le typage
            $auteur,
            $data->numeroCheque
        );

        /*
            - LES TOTAUX SE RECOMPOSENT ICI, à partir des versements écrits, et non de ce qui avait
              été demandé : une part réglée à l'autre guichet pendant que l'opérateur cochait est
              écartée en silence par le service, et l'écran doit annoncer ce qui est VRAIMENT sorti.
        */
        $sortie = new PaiementLotOutput();

        foreach($paiements as $paiement) {
            ++$sortie->nombre;
            $sortie->montant += $paiement->getMontant();
            $sortie->montantProduit += $paiement->getMontantproduit();
            $sortie->montantTransport += $paiement->getMontanttransport();
            $sortie->references[] = (string) $paiement->getReference();
            /* L'identifiant en plus de la référence : c'est à la LIGNE qu'un justificatif se rattache, et le lot n'en produit qu'un papier. */
            $sortie->ids[] = (int) $paiement->getId();
        }

        return $sortie;
    }
}
