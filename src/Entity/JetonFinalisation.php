<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'jeton_finalisation')]
#[ORM\Index(name: 'idx_jeton_finalisation_disponible', columns: ['disponible_le', 'jeton_id'])]
class JetonFinalisation
{
    #[ORM\Id]
    #[ORM\Column(name: 'jeton_id', type: 'integer')]
    private int $jetonId;

    // Tant que le résultat de l'envoi est inconnu, la finalisation doit préserver les liens précédents.
    #[ORM\Column(name: 'envoye', type: 'boolean', nullable: true)]
    private ?bool $envoye = null;

    #[ORM\Column(name: 'disponible_le', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $disponibleLe;

    #[ORM\Column(name: 'cree_le', type: 'utc_datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $creeLe = null;
}
