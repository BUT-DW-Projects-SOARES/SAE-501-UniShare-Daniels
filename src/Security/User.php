<?php

namespace App\Security;

use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** Transporte les attributs utiles à Symfony Security et à l’affichage du compte. */
final class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    public const DEMO_TEACHER_ADDRESSES = ['florian.seitz@sae501.fr', 'daniels.soares@sae501.fr'];
    public const DEMO_FIXTURE_DOMAIN = 'demo.unishare.invalid';

    public function __construct(
        private readonly int $id,
        private readonly string $email,
        private readonly string $fullName,
        private readonly string $role,
        private readonly string $password,
        private readonly ?string $adeIdentifier = null,
        private readonly bool $hasAvatar = false,
        private readonly ?string $themePreference = null,
    ) {}

    public static function isDemoAddress(string $email): bool
    {
        return $email === 'admin@sae501.fr' || self::isDemoTeacherAddress($email);
    }

    public static function isDemoTeacherAddress(string $email): bool
    {
        $email = strtolower($email);

        return in_array($email, self::DEMO_TEACHER_ADDRESSES, true) ||
            str_ends_with($email, '@' . self::DEMO_FIXTURE_DOMAIN);
    }

    public function isDemoAccount(): bool
    {
        return self::isDemoAddress($this->email);
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getFullName(): string
    {
        return $this->fullName;
    }

    public function getThemePreference(): ?string
    {
        return $this->themePreference;
    }

    public function hasAvatar(): bool
    {
        return $this->hasAvatar;
    }

    public function getAdeIdentifier(): ?string
    {
        return $this->adeIdentifier;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return [$this->role];
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function eraseCredentials(): void {}

    /** L’empreinte de session détecte un changement de mot de passe sans sérialiser son hash complet.
     * @return array<string, mixed> */
    public function __serialize(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'fullName' => $this->fullName,
            'role' => $this->role,
            'adeIdentifier' => $this->adeIdentifier,
            'hasAvatar' => $this->hasAvatar,
            'themePreference' => $this->themePreference,
            'password' => hash('crc32c', $this->password),
        ];
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        $this->id = $data['id'];
        $this->email = $data['email'];
        $this->fullName = $data['fullName'];
        $this->role = $data['role'];
        $this->password = $data['password'];
        $this->adeIdentifier = $data['adeIdentifier'] ?? null;
        $this->hasAvatar = $data['hasAvatar'] ?? false;
        $this->themePreference = $data['themePreference'] ?? null;
    }
}
