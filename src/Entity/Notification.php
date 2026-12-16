<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Repository\NotificationRepository;

#[ORM\Entity(repositoryClass: NotificationRepository::class)]
#[ORM\Table(name: 'notification')]
#[ORM\Index(name: 'ix_notification_destinataire_non_lue', columns: ['utilisateur_id', 'masquee_le', 'lue_le'])]
#[ORM\Index(name: 'ix_notification_acteur', columns: ['acteur_id'])]
class Notification
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Utilisateur::class)]
    #[ORM\JoinColumn(name: 'utilisateur_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Utilisateur $utilisateur = null;

    #[ORM\Column(name: 'type', type: 'string', length: 60)]
    private string $type = '';

    #[ORM\Column(name: 'contenu', type: 'string', length: 500)]
    private string $contenu = '';

    #[ORM\Column(name: 'cree_le', type: 'utc_datetime_immutable', options: ['default' => 'CURRENT_TIMESTAMP'])]
    private \DateTimeImmutable $creeLe;

    #[ORM\Column(name: 'lue_le', type: 'utc_datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lueLe = null;

    // Une notification masquée sur le site peut encore servir à l'envoi par courriel ou par Push.
    #[ORM\Column(name: 'masquee_le', type: 'utc_datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $masqueeLe = null;

    #[ORM\ManyToOne(targetEntity: Utilisateur::class)]
    #[ORM\JoinColumn(name: 'acteur_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?Utilisateur $acteur = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUtilisateur(): ?Utilisateur
    {
        return $this->utilisateur;
    }

    public function setUtilisateur(?Utilisateur $value): self
    {
        $this->utilisateur = $value;

        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $value): self
    {
        $this->type = $value;

        return $this;
    }

    public function getContenu(): string
    {
        return $this->contenu;
    }

    public function setContenu(string $value): self
    {
        $this->contenu = $value;

        return $this;
    }

    public function getCreeLe(): \DateTimeImmutable
    {
        return $this->creeLe;
    }

    public function setCreeLe(\DateTimeImmutable $value): self
    {
        $this->creeLe = $value;

        return $this;
    }

    public function getLueLe(): ?\DateTimeImmutable
    {
        return $this->lueLe;
    }

    public function setLueLe(?\DateTimeImmutable $value): self
    {
        $this->lueLe = $value;

        return $this;
    }

    public function getMasqueeLe(): ?\DateTimeImmutable
    {
        return $this->masqueeLe;
    }

    public function setMasqueeLe(?\DateTimeImmutable $value): self
    {
        $this->masqueeLe = $value;

        return $this;
    }

    public function getActeur(): ?Utilisateur
    {
        return $this->acteur;
    }

    public function setActeur(?Utilisateur $value): self
    {
        $this->acteur = $value;

        return $this;
    }
}
