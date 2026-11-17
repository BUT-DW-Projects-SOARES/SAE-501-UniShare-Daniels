<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Repository\ParametreRepository;

/** Représente une ligne du schéma UniShare existant. */
#[ORM\Entity(repositoryClass: ParametreRepository::class)]
#[ORM\Table(name: 'parametre')]
class Parametre
{
    #[ORM\Id]
    #[ORM\Column(name: 'cle', type: 'string', length: 80)]
    private string $cle = '';

    #[ORM\Column(name: 'valeur', type: 'string', length: 255)]
    private string $valeur = '';

    public function getCle(): string
    {
        return $this->cle;
    }

    public function setCle(string $value): self
    {
        $this->cle = $value;

        return $this;
    }

    public function getValeur(): string
    {
        return $this->valeur;
    }

    public function setValeur(string $value): self
    {
        $this->valeur = $value;

        return $this;
    }
}
