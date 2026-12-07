<?php

namespace App\Repository;

use App\Domain\Enum\StatutPoste;
use App\Entity\Poste;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Poste>
 */
class PosteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Poste::class);
    }

    /*
        - Le poste d'une installation. 'deletedAt' n'est pas filtré, et c'est exprès : l'index
          unique de la base ne fait pas la différence non plus. Une installation tenue par un poste
          à la corbeille est tenue tout court, et la retrouver vaut mieux qu'échouer sur l'index.
    */
    public function findParInstallation(string $installationId): ?Poste
    {
        return $this->findOneBy(['installationId' => trim($installationId)]);
    }

    /* Le poste qui présente ce code. L'empreinte est la clé : le code en clair n'est jamais en base. */
    public function findParEmpreinte(string $empreinte): ?Poste
    {
        return $this->findOneBy(['empreinteCode' => $empreinte]);
    }

    /*
        - Un autre poste ACTIF portant déjà cette licence. C'est le garde-fou contre le fichier .lic
          recopié d'un ordinateur à l'autre : la licence lie un droit à une machine, pas à un parc.
        - Les postes révoqués ne comptent pas : leur licence doit pouvoir resservir après un
          remplacement de matériel décidé au siège.
    */
    public function findAutreActifAvecLicence(string $licenceId, ?string $saufInstallationId = null): ?Poste
    {
        $qb = $this->createQueryBuilder('p')
            ->andWhere('p.licenceId = :licence')
            ->andWhere('p.statut = :actif')
            ->setParameter('licence', $licenceId)
            ->setParameter('actif', StatutPoste::ACTIF)
            ->setMaxResults(1);

        if($saufInstallationId !== null) {
            $qb->andWhere('p.installationId != :installation')->setParameter('installation', trim($saufInstallationId));
        }

        return $qb->getQuery()->getOneOrNullResult();
    }
}
