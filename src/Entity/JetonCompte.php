<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Repository\JetonCompteRepository;

#[ORM\Entity(repositoryClass: JetonCompteRepository::class)]
#[ORM\Table(name: 'jeton_compte')]
#[ORM\UniqueConstraint(name: 'uq_jeton_compte_jeton_hash', columns: ['jeton_hash'])]
#[ORM\Index(name: 'fk_jeton_compte_utilisateur_id', columns: ['utilisateur_id'])]
class JetonCompte
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Utilisateur::class)]
    #[ORM\JoinColumn(name: 'utilisateur_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Utilisateur $utilisateur = null;

    #[ORM\Column(name: 'type', type: 'string', length: 20)]
    private string $type = '';

    #[ORM\Column(name: 'jeton_hash', type: 'string', length: 64, options: ['fixed' => true])]
    private string $jetonHash = '';

    #[ORM\Column(name: 'expire_le', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $expireLe;

    // Un lien plus récent peut invalider ce jeton sans que son destinataire ait cliqué dessus.
    #[ORM\Column(name: 'utilise_le', type: 'utc_datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $utiliseLe = null;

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

    public function getUtiliseLe(): ?\DateTimeImmutable
    {
        return $this->utiliseLe;
    }

    public function setUtiliseLe(?\DateTimeImmutable $value): self
    {
        $this->utiliseLe = $value;

        return $this;
    }
}
