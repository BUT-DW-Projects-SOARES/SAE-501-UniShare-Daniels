<?php

namespace App\Security;

use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/** Recharge le compte en base pour appliquer les suspensions et les changements de rôle. */
final class UserProvider implements UserProviderInterface
{
    public function __construct(private readonly Connection $connection) {}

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
        $row = $this->connection->fetchAssociative(
            'SELECT id, email, prenom, nom, role, mot_de_passe_hash, ade_identifiant, (avatar IS NOT NULL) AS has_avatar, theme_preference
             FROM utilisateur
             WHERE ' .
                $column .
                ' = ? AND email_verifie_le IS NOT NULL AND approuve_le IS NOT NULL AND suspendu_le IS NULL',
            [$value],
        );
        if ($row === false) {
            throw new UserNotFoundException();
        }

        return new User(
            (int) $row['id'],
            $row['email'],
            $row['prenom'] . ' ' . $row['nom'],
            $row['role'],
            $row['mot_de_passe_hash'],
            $row['ade_identifiant'],
            (bool) $row['has_avatar'],
            $row['theme_preference'],
        );
    }
}
