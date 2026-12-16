<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Repository\ChangementEmailRepository;

/** Une seule demande par compte reste en attente de confirmation après l'envoi du nouveau lien. */
#[ORM\Entity(repositoryClass: ChangementEmailRepository::class)]
#[ORM\Table(name: 'changement_email')]
#[ORM\UniqueConstraint(name: 'jeton_hash', columns: ['jeton_hash'])]
class ChangementEmail
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Utilisateur::class)]
    #[ORM\JoinColumn(name: 'utilisateur_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Utilisateur $utilisateur = null;

    #[ORM\Column(name: 'nouvelle_adresse', type: 'string', length: 180)]
    private string $nouvelleAdresse = '';

    #[ORM\Column(name: 'jeton_hash', type: 'string', length: 64, options: ['fixed' => true])]
    private string $jetonHash = '';

    #[ORM\Column(name: 'expire_le', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $expireLe;

    public function getUtilisateur(): ?Utilisateur
    {
        return $this->utilisateur;
    }

    public function setUtilisateur(?Utilisateur $value): self
    {
        $this->utilisateur = $value;

        return $this;
    }

    public function getNouvelleAdresse(): string
    {
        return $this->nouvelleAdresse;
    }

    public function setNouvelleAdresse(string $value): self
    {
        $this->nouvelleAdresse = $value;

        return $this;
    }

    public function getJetonHash(): string
    {
        return $this->jetonHash;
    }

    public function setJetonHash(string $value): self
    {
        $this->jetonHash = $value;

        return $this;
    }

    public function getExpireLe(): \DateTimeImmutable
    {
        return $this->expireLe;
    }

    public function setExpireLe(\DateTimeImmutable $value): self
    {
        $this->expireLe = $value;

        return $this;
    }
}
