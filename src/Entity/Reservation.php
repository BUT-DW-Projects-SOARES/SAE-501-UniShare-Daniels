<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Repository\ReservationRepository;

/** Accepter une invitation réutilise la place déjà réservée pendant l'attente de la réponse. */
#[ORM\Entity(repositoryClass: ReservationRepository::class)]
#[ORM\Table(name: 'reservation')]
#[ORM\UniqueConstraint(name: 'uq_reservation_equipage', columns: ['trajet_id', 'passager_id'])]
#[ORM\Index(name: 'fk_reservation_passager_id', columns: ['passager_id'])]
#[ORM\Index(name: 'ix_reservation_statut', columns: ['trajet_id', 'statut'])]
class Reservation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Trajet::class)]
    #[ORM\JoinColumn(name: 'trajet_id', referencedColumnName: 'id', nullable: false)]
    private ?Trajet $trajet = null;

    #[ORM\ManyToOne(targetEntity: Utilisateur::class)]
    #[ORM\JoinColumn(name: 'passager_id', referencedColumnName: 'id', nullable: false)]
    private ?Utilisateur $passager = null;

    #[ORM\Column(name: 'statut', type: 'string', length: 20)]
    private string $statut = '';

    #[ORM\Column(name: 'reserve_le', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $reserveLe;

    #[ORM\Column(name: 'annule_le', type: 'utc_datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $annuleLe = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTrajet(): ?Trajet
    {
        return $this->trajet;
    }

    public function setTrajet(?Trajet $value): self
    {
        $this->trajet = $value;

        return $this;
    }

    public function getPassager(): ?Utilisateur
    {
        return $this->passager;
    }

    public function setPassager(?Utilisateur $value): self
    {
        $this->passager = $value;

        return $this;
    }

    public function getStatut(): string
    {
        return $this->statut;
    }

    public function setStatut(string $value): self
    {
        $this->statut = $value;

        return $this;
    }

    public function getReserveLe(): \DateTimeImmutable
    {
        return $this->reserveLe;
    }

    public function setReserveLe(\DateTimeImmutable $value): self
    {
        $this->reserveLe = $value;

        return $this;
    }

    public function getAnnuleLe(): ?\DateTimeImmutable
    {
        return $this->annuleLe;
    }

    public function setAnnuleLe(?\DateTimeImmutable $value): self
    {
        $this->annuleLe = $value;

        return $this;
    }
}
