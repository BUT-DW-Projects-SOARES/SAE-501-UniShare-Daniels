<?php

namespace App\Security;

use App\Service\Persistence\OrmStore;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/** Recharge le compte en base pour appliquer les suspensions et les changements de rôle. */
final class UserProvider implements UserProviderInterface
{
    public function __construct(private readonly OrmStore $orm) {}

    public function loadUserByIdentifier(string $identifier): User
    {
        return $this->findActiveUser('email', mb_strtolower(trim($identifier)));
    }

    public function refreshUser(UserInterface $user): User
    {
        if (!($user instanceof User)) {
            throw new UnsupportedUserException();
        }

        return $this->findActiveUser('id', $user->getId());
    }

    public function supportsClass(string $class): bool
    {
        return $class === User::class;
    }

    private function findActiveUser(string $column, int|string $value): User
    {
        $row = $this->orm
            ->manager()
            ->getRepository(\App\Entity\Utilisateur::class)
            ->securityProjection($column, $value);
        if ($row === null) {
            throw new UserNotFoundException();
        }

        return new User(
            (int) $row['id'],
            $row['email'],
            $row['prenom'] . ' ' . $row['nom'],
            $row['role'],
            $row['motDePasseHash'],
            $row['adeIdentifiant'],
            (bool) $row['has_avatar'],
            $row['themePreference'],
        );
    }
}
