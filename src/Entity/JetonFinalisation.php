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

    #[ORM\Column(name: 'envoye', type: 'boolean')]
    private bool $envoye;

    #[ORM\Column(name: 'disponible_le', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $disponibleLe;
}
