<?php

namespace App\Controller;

use App\Domain\Raccordement\RaccordementRefuse;
use App\Domain\Raccordement\RaccordementService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/*
    - Les deux routes que le poste appelle pour exister aux yeux du serveur. Elles sont PUBLIQUES au
      sens du pare-feu, et c'est volontaire : un poste tout neuf n'a aucune identité à présenter.
      Ce qui les protège n'est pas un mot de passe, c'est la signature Ed25519 de sa licence.

    - Aucune logique ici. Le contrôleur lit le corps, appelle le service et met en forme le refus :
      tout le reste — contrôles, rapprochements, écritures — est dans 'RaccordementService', qui est
      testable sans traverser HTTP.

    - LE MOTIF D'UN REFUS EST FAIT POUR ÊTRE AFFICHÉ TEL QUEL sur le poste, en français, à quelqu'un
      qui tient une barrière. Il ne dit jamais si une entreprise ou un site existe déjà côté
      serveur : un refus ne doit pas servir à énumérer les clients.
*/
#[Route('/api', name: 'raccordement.')]
final class RaccordementController extends AbstractController
{
    public function __construct(
        private readonly RaccordementService $raccordement,
        private readonly RateLimiterFactoryInterface $raccordementLimiter
    )
    {
    }

    #[Route('/raccordement', name: 'index', methods: ['POST'])]
    public function raccorder(Request $request): JsonResponse
    {
        return $this->repondre($request, fn(array $corps) => $this->raccordement->raccorder($corps, new \DateTimeImmutable()));
    }

    #[Route('/raccordement/mise-a-jour', name: 'mise_a_jour', methods: ['POST'])]
    public function mettreAJour(Request $request): JsonResponse
    {
        return $this->repondre($request, fn(array $corps) => $this->raccordement->mettreAJour($corps, new \DateTimeImmutable()));
    }

    /**
     * @param callable(array<string, mixed>): array{statut: int, corps: array<string, mixed>} $traitement
     */
    private function repondre(Request $request, callable $traitement): JsonResponse
    {
        if(!$this->raccordementLimiter->create($request->getClientIp())->consume()->isAccepted()) {
            return $this->json([
                'code' => 'trop_de_tentatives',
                'message' => 'Trop de tentatives depuis cet accès. Réessayez dans quelques minutes.',
            ], 429);
        }

        try {
            $resultat = $traitement($this->corps($request));
        } catch(RaccordementRefuse $refus) {
            return $this->json($refus->corps(), $refus->refus->statut());
        }

        return $this->json($resultat['corps'], $resultat['statut']);
    }

    /* Un corps illisible est un corps vide : le service dira lui-même quels champs manquent, avec leur chemin, plutôt qu'un « JSON invalide » que l'exploitant ne saurait pas corriger. */
    /** @return array<string, mixed> */
    private function corps(Request $request): array
    {
        $corps = json_decode($request->getContent(), true);

        return is_array($corps) ? $corps : [];
    }
}
