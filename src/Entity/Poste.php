<?php

namespace App\Entity;

use App\Domain\Enum\Formule;
use App\Domain\Enum\StatutPoste;
use App\Repository\PosteRepository;
use Doctrine\ORM\Mapping as ORM;

/*
    - Un ordinateur de pesée raccordé à MyWebPesée. C'est la pièce qui manquait : le serveur savait
      déjà représenter le client, le pont bascule et le compte machine, mais rien ne disait QUEL
      ordinateur parle, ni sous quelle licence.

    - LE POSTE N'EST PAS UNE IDENTITÉ. Il ne s'authentifie pas : il désigne un site, et c'est le
      compte machine de ce site qui reçoit le jeton. Tout le cloisonnement du serveur continue donc
      de reposer sur le compte, pas sur cette table — rien à réécrire ailleurs.

    - PAS D'API PLATFORM ici, volontairement. Aucun écran n'expose un poste pour l'instant, et une
      ressource exposée « au cas où » ouvrirait une lecture sur l'empreinte d'un secret.

    - Ce qu'il garde de la licence — numéro, formule, échéance — est une PHOTOGRAPHIE prise au
      raccordement, pas une vérité permanente : c'est le poste qui annonce son renouvellement par
      la mise à jour. Sans cela, une licence renouvelée au siège n'arriverait jamais jusqu'ici.
*/
#[ORM\Entity(repositoryClass: PosteRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_poste_installation', fields: ['installationId'])]
#[ORM\UniqueConstraint(name: 'uniq_poste_empreinte', fields: ['empreinteCode'])]
#[ORM\Index(name: 'idx_poste_licence', fields: ['licenceId'])]
class Poste extends EntityBase
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /*
        - Le pont bascule dont ce poste pousse les pesées, et par ricochet son entreprise et son
          compte machine. Un poste sans site n'a aucun sens : la relation n'est pas nullable.
        - 'ManyToOne' et non 'OneToOne' : rien n'interdit deux ordinateurs sur un même pont, et
          l'unicité qui compte est celle de l'installation, pas celle du site.
    */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Site $site = null;

    /* L'UUID tiré une fois par installation du logiciel. C'est LUI qui identifie le poste d'une requête à l'autre, et c'est pour ça qu'il est unique : deux réinstallations successives sont deux postes. */
    #[ORM\Column(length: 64)]
    private ?string $installationId = null;

    /* Le code du disque, tel que la licence le porte. Vérifié à chaque appel : une licence recopiée sur un autre ordinateur ne vaut rien. */
    #[ORM\Column(length: 64)]
    private ?string $machine = null;

    /*
        - L'EMPREINTE du code de poste, jamais le code. Un SHA-256 sans sel, parce qu'il faut
          retrouver un poste à partir du seul code présenté : une empreinte salée obligerait à
          comparer ligne à ligne toute la table.
        - Le code lui-même est tiré au hasard sur 32 caractères, ce qui met la recherche exhaustive
          hors de portée et rend le sel sans objet ici.
    */
    #[ORM\Column(length: 64)]
    private ?string $empreinteCode = null;

    #[ORM\Column(length: 64)]
    private ?string $licenceId = null;

    #[ORM\Column(type: 'date_immutable')]
    private ?\DateTimeImmutable $licenceEmiseLe = null; // Pour refuser une vieille licence réinstallée depuis une sauvegarde

    #[ORM\Column(length: 20, enumType: Formule::class)]
    private Formule $formule = Formule::BASIC;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $echeance = null; // 'null' = licence illimitée, et non échue

    #[ORM\Column(length: 20, enumType: StatutPoste::class)]
    private StatutPoste $statut = StatutPoste::ACTIF;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $dernierJetonAt = null; // Le seul moyen de repérer un poste qui s'est tu

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSite(): ?Site
    {
        return $this->site;
    }

    public function setSite(Site $site): static
    {
        $this->site = $site;

        return $this;
    }

    /* L'entreprise du poste n'est pas une colonne : elle est celle de son site, et la dupliquer ouvrirait la porte à deux vérités. */
    public function getEntreprise(): ?Entreprise
    {
        return $this->site?->getEntreprise();
    }

    public function getInstallationId(): ?string
    {
        return $this->installationId;
    }

    public function setInstallationId(string $installationId): static
    {
        $this->installationId = trim($installationId);

        return $this;
    }

    public function getMachine(): ?string
    {
        return $this->machine;
    }

    public function setMachine(string $machine): static
    {
        $this->machine = trim($machine);

        return $this;
    }

    public function getEmpreinteCode(): ?string
    {
        return $this->empreinteCode;
    }

    public function setEmpreinteCode(string $empreinteCode): static
    {
        $this->empreinteCode = $empreinteCode;

        return $this;
    }

    public function getLicenceId(): ?string
    {
        return $this->licenceId;
    }

    public function setLicenceId(string $licenceId): static
    {
        $this->licenceId = $licenceId;

        return $this;
    }

    public function getLicenceEmiseLe(): ?\DateTimeImmutable
    {
        return $this->licenceEmiseLe;
    }

    public function setLicenceEmiseLe(\DateTimeImmutable $licenceEmiseLe): static
    {
        $this->licenceEmiseLe = $licenceEmiseLe;

        return $this;
    }

    public function getFormule(): Formule
    {
        return $this->formule;
    }

    public function setFormule(Formule $formule): static
    {
        $this->formule = $formule;

        return $this;
    }

    public function getEcheance(): ?\DateTimeImmutable
    {
        return $this->echeance;
    }

    public function setEcheance(?\DateTimeImmutable $echeance): static
    {
        $this->echeance = $echeance;

        return $this;
    }

    public function getStatut(): StatutPoste
    {
        return $this->statut;
    }

    public function setStatut(StatutPoste $statut): static
    {
        $this->statut = $statut;

        return $this;
    }

    public function estActif(): bool
    {
        return $this->statut === StatutPoste::ACTIF;
    }

    public function getDernierJetonAt(): ?\DateTimeImmutable
    {
        return $this->dernierJetonAt;
    }

    public function setDernierJetonAt(?\DateTimeImmutable $dernierJetonAt): static
    {
        $this->dernierJetonAt = $dernierJetonAt;

        return $this;
    }

    /* L'échéance se compare à la DATE du serveur et non à l'instant : une licence qui finit aujourd'hui vaut toute la journée. */
    public function licenceEchue(\DateTimeImmutable $maintenant): bool
    {
        return $this->echeance !== null && $this->echeance->format('Y-m-d') < $maintenant->format('Y-m-d');
    }

    /* Ce que le poste a le droit de faire aujourd'hui, et le seul contrôle qui garde la délivrance d'un jeton. */
    public function peutSynchroniser(\DateTimeImmutable $maintenant): bool
    {
        return $this->estActif() && $this->formule->ouvreLaSynchronisation() && !$this->licenceEchue($maintenant);
    }
}
