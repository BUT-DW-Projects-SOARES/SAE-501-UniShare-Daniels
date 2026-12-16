<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Repository\PushSubscriptionRepository;

#[ORM\Entity(repositoryClass: PushSubscriptionRepository::class)]
#[ORM\Table(name: 'push_subscription')]
#[ORM\UniqueConstraint(name: 'uq_push_endpoint', columns: ['endpoint_hash'])]
#[ORM\Index(name: 'ix_push_user', columns: ['utilisateur_id'])]
class PushSubscription
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Utilisateur::class)]
    #[ORM\JoinColumn(name: 'utilisateur_id', nullable: false, onDelete: 'CASCADE')]
    private ?Utilisateur $utilisateur = null;

    #[ORM\Column(name: 'endpoint', type: 'string', length: 2048)]
    private string $endpoint = '';

    // L'unicité de cette empreinte empêche deux comptes de partager le même abonnement du navigateur.
    #[ORM\Column(name: 'endpoint_hash', type: 'string', length: 64)]
    private string $endpointHash = '';

    #[ORM\Column(name: 'p256dh', type: 'string', length: 87)]
    private string $p256dh = '';

    #[ORM\Column(name: 'auth', type: 'string', length: 22)]
    private string $auth = '';

    #[ORM\Column(name: 'cree_le', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $creeLe;

    public function getId(): ?int
    {
        return $this->id;
    }
}
