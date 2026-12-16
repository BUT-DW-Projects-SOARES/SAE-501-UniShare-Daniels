<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Repository\PushOutboxRepository;

/** Une livraison par abonnement permet de relancer uniquement les envois en échec. */
#[ORM\Entity(repositoryClass: PushOutboxRepository::class)]
#[ORM\Table(name: 'push_outbox')]
#[ORM\UniqueConstraint(name: 'uq_push_delivery', columns: ['subscription_id', 'notification_id'])]
#[ORM\Index(name: 'ix_push_due', columns: ['disponible_le'])]
#[ORM\Index(name: 'ix_push_notification', columns: ['notification_id'])]
class PushOutbox
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: PushSubscription::class)]
    #[ORM\JoinColumn(name: 'subscription_id', nullable: false, onDelete: 'CASCADE')]
    private ?PushSubscription $subscription = null;

    #[ORM\ManyToOne(targetEntity: Notification::class)]
    #[ORM\JoinColumn(name: 'notification_id', nullable: false, onDelete: 'CASCADE')]
    private ?Notification $notification = null;

    #[ORM\Column(name: 'tentatives', type: 'smallint', options: ['default' => 0])]
    private int $tentatives = 0;

    #[ORM\Column(name: 'disponible_le', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $disponibleLe;

    #[ORM\Column(name: 'cree_le', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $creeLe;

    public function getId(): ?int
    {
        return $this->id;
    }
}
