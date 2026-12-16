<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ride_mail_outbox')]
#[ORM\Index(name: 'ix_ride_mail_due', columns: ['etat', 'disponible_le', 'notification_id'])]
#[ORM\Index(name: 'ix_ride_mail_started', columns: ['etat', 'commence_le'])]
#[ORM\Index(name: 'ix_ride_mail_expiry', columns: ['cree_le'])]
class RideMailOutbox
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Notification::class)]
    #[ORM\JoinColumn(name: 'notification_id', nullable: false, onDelete: 'CASCADE')]
    private Notification $notification;

    #[ORM\Column(length: 10)]
    private string $etat;

    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    private int $tentatives = 0;

    // Le décalage se compte en caractères pour retirer le préfixe du site même s'il contient des accents.
    #[ORM\Column(name: 'debut_contenu', type: 'smallint', options: ['default' => 0])]
    private int $debutContenu = 0;

    #[ORM\Column(name: 'disponible_le', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $disponibleLe;

    #[ORM\Column(name: 'cree_le', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $creeLe;

    #[ORM\Column(name: 'commence_le', type: 'utc_datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $commenceLe = null;
}
