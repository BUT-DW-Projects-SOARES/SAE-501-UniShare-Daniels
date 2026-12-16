<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Repository\UtilisateurRepository;

#[ORM\Entity(repositoryClass: UtilisateurRepository::class)]
#[ORM\Table(name: 'utilisateur')]
#[ORM\UniqueConstraint(name: 'uq_utilisateur_email', columns: ['email'])]
class Utilisateur
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'email', type: 'string', length: 180)]
    private string $email = '';

    #[ORM\Column(name: 'ade_identifiant', type: 'string', length: 100, nullable: true)]
    private ?string $adeIdentifiant = null;

    #[ORM\Column(name: 'prenom', type: 'string', length: 100)]
    private string $prenom = '';

    #[ORM\Column(name: 'nom', type: 'string', length: 100)]
    private string $nom = '';

    #[ORM\Column(name: 'mot_de_passe_hash', type: 'string', length: 255)]
    private string $motDePasseHash = '';

    #[ORM\Column(name: 'role', type: 'string', length: 20)]
    private string $role = '';

    #[ORM\Column(name: 'email_verifie_le', type: 'utc_datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $emailVerifieLe = null;

    #[ORM\Column(name: 'approuve_le', type: 'utc_datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $approuveLe = null;

    #[ORM\Column(name: 'suspendu_le', type: 'utc_datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $suspenduLe = null;

    #[ORM\Column(name: 'cree_le', type: 'utc_datetime_immutable')]
    private \DateTimeImmutable $creeLe;

    // Selon le pilote, Doctrine peut restituer le BLOB sous forme de flux ou de chaîne binaire.
    #[ORM\Column(name: 'avatar', type: 'blob', length: 16777215, nullable: true)]
    private mixed $avatar = null;

    #[ORM\Column(name: 'avatar_mime', type: 'string', length: 30, nullable: true)]
    private ?string $avatarMime = null;

    #[ORM\Column(name: 'notifications_site', type: 'boolean', options: ['default' => 1])]
    private bool $notificationsSite = true;

    #[ORM\Column(name: 'notifications_email', type: 'boolean', options: ['default' => 1])]
    private bool $notificationsEmail = true;

    #[ORM\Column(name: 'anonymise_le', type: 'utc_datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $anonymiseLe = null;

    #[ORM\Column(name: 'theme_preference', type: 'string', length: 10, nullable: true)]
    private ?string $themePreference = null;

    #[ORM\Column(name: 'presence_iut_jusqua', type: 'utc_datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $presenceIutJusqua = null;

    #[ORM\Column(name: 'presence_lieu', type: 'string', length: 10, nullable: true)]
    private ?string $presenceLieu = null;

    #[ORM\Column(name: 'notifications_push', type: 'boolean', options: ['default' => 0])]
    private bool $notificationsPush = false;

    #[ORM\Column(name: 'attente_max_aller', type: 'integer', options: ['default' => 240])]
    private int $attenteMaxAller = 240;

    #[ORM\Column(name: 'attente_max_retour', type: 'integer', options: ['default' => 240])]
    private int $attenteMaxRetour = 240;

    // Ce seuil se compare aux départs en heure locale et préserve les trajets pour les statistiques.
    #[ORM\Column(name: 'historique_trajets_masque_jusqua', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $historiqueTrajetsMasqueJusqua = null;

    public function getAttenteMaxAller(): int
    {
        return $this->attenteMaxAller;
    }

    public function setAttenteMaxAller(int $value): self
    {
        \App\Service\Covoiturage\CompatibilityScorer::validateTolerance($value);
        $this->attenteMaxAller = $value;
        return $this;
    }

    public function getAttenteMaxRetour(): int
    {
        return $this->attenteMaxRetour;
    }

    public function setAttenteMaxRetour(int $value): self
    {
        \App\Service\Covoiturage\CompatibilityScorer::validateTolerance($value);
        $this->attenteMaxRetour = $value;
        return $this;
    }

    public function getNotificationsPush(): bool
    {
        return $this->notificationsPush;
    }

    public function setNotificationsPush(bool $value): self
    {
        $this->notificationsPush = $value;
        return $this;
    }

    public function getPresenceLieu(): ?string
    {
        return $this->presenceLieu;
    }

    public function setPresenceLieu(?string $value): self
    {
        $this->presenceLieu = $value;
        return $this;
    }

    public function getPresenceIutJusqua(): ?\DateTimeImmutable
    {
        return $this->presenceIutJusqua;
    }

    public function setPresenceIutJusqua(?\DateTimeImmutable $value): self
    {
        $this->presenceIutJusqua = $value;
        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $value): self
    {
        $this->email = $value;

        return $this;
    }

    public function getAdeIdentifiant(): ?string
    {
        return $this->adeIdentifiant;
    }

    public function setAdeIdentifiant(?string $value): self
    {
        $this->adeIdentifiant = $value;

        return $this;
    }

    public function getPrenom(): string
    {
        return $this->prenom;
    }

    public function setPrenom(string $value): self
    {
        $this->prenom = $value;

        return $this;
    }

    public function getNom(): string
    {
        return $this->nom;
    }

    public function setNom(string $value): self
    {
        $this->nom = $value;

        return $this;
    }

    public function getMotDePasseHash(): string
    {
        return $this->motDePasseHash;
    }

    public function setMotDePasseHash(string $value): self
    {
        $this->motDePasseHash = $value;

        return $this;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function setRole(string $value): self
    {
        $this->role = $value;

        return $this;
    }

    public function getEmailVerifieLe(): ?\DateTimeImmutable
    {
        return $this->emailVerifieLe;
    }

    public function setEmailVerifieLe(?\DateTimeImmutable $value): self
    {
        $this->emailVerifieLe = $value;

        return $this;
    }

    public function getApprouveLe(): ?\DateTimeImmutable
    {
        return $this->approuveLe;
    }

    public function setApprouveLe(?\DateTimeImmutable $value): self
    {
        $this->approuveLe = $value;

        return $this;
    }

    public function getSuspenduLe(): ?\DateTimeImmutable
    {
        return $this->suspenduLe;
    }

    public function setSuspenduLe(?\DateTimeImmutable $value): self
    {
        $this->suspenduLe = $value;

        return $this;
    }

    public function getCreeLe(): \DateTimeImmutable
    {
        return $this->creeLe;
    }

    public function setCreeLe(\DateTimeImmutable $value): self
    {
        $this->creeLe = $value;

        return $this;
    }

    public function getAvatar(): mixed
    {
        return $this->avatar;
    }

    public function setAvatar(mixed $value): self
    {
        $this->avatar = $value;

        return $this;
    }

    public function getAvatarMime(): ?string
    {
        return $this->avatarMime;
    }

    public function setAvatarMime(?string $value): self
    {
        $this->avatarMime = $value;

        return $this;
    }

    public function getNotificationsSite(): bool
    {
        return $this->notificationsSite;
    }

    public function setNotificationsSite(bool $value): self
    {
        $this->notificationsSite = $value;
        return $this;
    }

    public function getNotificationsEmail(): bool
    {
        return $this->notificationsEmail;
    }

    public function setNotificationsEmail(bool $value): self
    {
        $this->notificationsEmail = $value;

        return $this;
    }

    public function getAnonymiseLe(): ?\DateTimeImmutable
    {
        return $this->anonymiseLe;
    }

    public function setAnonymiseLe(?\DateTimeImmutable $value): self
    {
        $this->anonymiseLe = $value;

        return $this;
    }

    public function getThemePreference(): ?string
    {
        return $this->themePreference;
    }

    public function setThemePreference(?string $value): self
    {
        $this->themePreference = $value;

        return $this;
    }
}
