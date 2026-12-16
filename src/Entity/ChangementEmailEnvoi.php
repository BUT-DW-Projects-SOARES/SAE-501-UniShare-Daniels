<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Cette demande provisoire permet de confirmer le lien avant la fin du traitement de l'envoi. */
#[ORM\Entity]
#[ORM\Table(name: 'changement_email_envoi')]
#[ORM\Index(name: 'ix_changement_email_envoi_user', columns: ['utilisateur_id'])]
#[ORM\Index(name: 'ix_changement_email_envoi_expire', columns: ['expire_le'])]
class ChangementEmailEnvoi
{
    #[ORM\Id]
    #[ORM\Column(name: 'jeton_hash', type: 'string', length: 64, options: ['fixed' => true])]
    private string $jetonHash;

    #[ORM\ManyToOne(targetEntity: Utilisateur::class)]
    #[ORM\JoinColumn(name: 'utilisateur_id', nullable: false, onDelete: 'CASCADE')]
    private Utilisateur $utilisateur;

    #[ORM\Column(name: 'nouvelle_adresse', length: 180)]
    private string $nouvelleAdresse;

    #[ORM\Column(name: 'expire_le', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $expireLe;
}
