<?php

namespace App\Repository;

use App\Entity\Utilisateur;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Utilisateur> */
final class UtilisateurRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Utilisateur::class);
    }

    public function securityProjection(string $field, int|string $value): ?array
    {
        if (!in_array($field, ['id', 'email'], true)) {
            throw new \InvalidArgumentException('Identifiant inconnu.');
        }

        return $this->createQueryBuilder('u')
            ->select('u.id, u.email, u.prenom, u.nom, u.role, u.motDePasseHash, u.adeIdentifiant, u.themePreference')
            ->addSelect('CASE WHEN u.avatar IS NULL THEN 0 ELSE 1 END AS has_avatar')
            ->where('u.' . $field . ' = :value')
            ->andWhere('u.emailVerifieLe IS NOT NULL AND u.approuveLe IS NOT NULL AND u.suspenduLe IS NULL')
            ->setParameter('value', $value)
            ->getQuery()
            ->getOneOrNullResult(\Doctrine\ORM\Query::HYDRATE_ARRAY);
    }
}
