<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Repository\CalendrierAdeRepository;

/** Conserve le lien ADE chiffre et son dernier resultat de synchronisation. */
#[ORM\Entity(repositoryClass: CalendrierAdeRepository::class)]
#[ORM\Table(name: 'calendrier_ade')]
#[ORM\UniqueConstraint(name: 'uq_calendrier_ade_utilisateur_id', columns: ['utilisateur_id'])]
class CalendrierAde
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Utilisateur::class)]
    #[ORM\JoinColumn(name: 'utilisateur_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Utilisateur $utilisateur = null;

    #[ORM\Column(name: 'url_ical_chiffree', type: 'text', length: 65535)]
    private string $urlIcalChiffree = '';

    #[ORM\Column(name: 'derniere_reussite_le', type: 'utc_datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $derniereReussiteLe = null;

    #[ORM\Column(name: 'statut_sync', type: 'string', length: 20)]
    private string $statutSync = '';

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

    public function getUrlIcalChiffree(): string
    {
        return $this->urlIcalChiffree;
    }

    public function setUrlIcalChiffree(string $value): self
    {
        $this->urlIcalChiffree = $value;

        return $this;
    }

    public function getDerniereReussiteLe(): ?\DateTimeImmutable
    {
        return $this->derniereReussiteLe;
    }

    public function setDerniereReussiteLe(?\DateTimeImmutable $value): self
    {
        $this->derniereReussiteLe = $value;

        return $this;
    }

    public function getStatutSync(): string
    {
        return $this->statutSync;
    }

    public function setStatutSync(string $value): self
    {
        $this->statutSync = $value;

        return $this;
    }
}
