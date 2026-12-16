<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Repository\CreneauCoursRepository;

/** Un cours qui traverse minuit produit un créneau par jour local de présence, avec des bornes en UTC. */
#[ORM\Entity(repositoryClass: CreneauCoursRepository::class)]
#[ORM\Table(name: 'creneau_cours')]
#[ORM\UniqueConstraint(name: 'uq_creneau_occurrence', columns: ['calendrier_id', 'uid_ical', 'identifiant_occurrence'])]
#[ORM\Index(name: 'ix_creneau_date', columns: ['date_locale'])]
class CreneauCours
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: CalendrierAde::class)]
    #[ORM\JoinColumn(name: 'calendrier_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?CalendrierAde $calendrier = null;

    #[ORM\Column(name: 'uid_ical', type: 'string', length: 255, options: ['collation' => 'utf8mb4_bin'])]
    private string $uidIcal = '';

    #[ORM\Column(name: 'identifiant_occurrence', type: 'string', length: 100, options: ['collation' => 'utf8mb4_bin'])]
    private string $identifiantOccurrence = '';

    #[ORM\Column(name: 'date_locale', type: 'date_immutable')]
    private \DateTimeImmutable $dateLocale;

    #[ORM\Column(name: 'debut_utc', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $debutUtc;

    #[ORM\Column(name: 'fin_utc', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $finUtc;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCalendrier(): ?CalendrierAde
    {
        return $this->calendrier;
    }

    public function setCalendrier(?CalendrierAde $value): self
    {
        $this->calendrier = $value;

        return $this;
    }

    public function getUidIcal(): string
    {
        return $this->uidIcal;
    }

    public function setUidIcal(string $value): self
    {
        $this->uidIcal = $value;

        return $this;
    }

    public function getIdentifiantOccurrence(): string
    {
        return $this->identifiantOccurrence;
    }

    public function setIdentifiantOccurrence(string $value): self
    {
        $this->identifiantOccurrence = $value;

        return $this;
    }

    public function getDateLocale(): \DateTimeImmutable
    {
        return $this->dateLocale;
    }

    public function setDateLocale(\DateTimeImmutable $value): self
    {
        $this->dateLocale = $value;

        return $this;
    }

    public function getDebutUtc(): \DateTimeImmutable
    {
        return $this->debutUtc;
    }

    public function setDebutUtc(\DateTimeImmutable $value): self
    {
        $this->debutUtc = $value;

        return $this;
    }

    public function getFinUtc(): \DateTimeImmutable
    {
        return $this->finUtc;
    }

    public function setFinUtc(\DateTimeImmutable $value): self
    {
        $this->finUtc = $value;

        return $this;
    }
}
