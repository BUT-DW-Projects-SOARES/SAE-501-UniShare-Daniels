<?php

namespace App\Service\Admin;

use App\Service\Notification\NotificationService;
use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;

/** Gère la consultation et le nettoyage administratifs des notifications. */
final class AdminNotificationService
{
    private const PAGE_SIZE = 50;
    private readonly Connection $connection;

    public function __construct(private readonly OrmStore $orm)
    {
        $this->connection = $orm->connection();
    }

    public function notifications(string $type, string $status, int $page): array
    {
        $builder = $this->connection
            ->createQueryBuilder()
            ->select(
                'n.id',
                'n.type',
                'n.contenu',
                'n.cree_le',
                'n.lue_le',
                'n.masquee_le',
                'u.id AS destinataire_id',
                '(u.avatar IS NOT NULL) AS has_avatar',
                "CONCAT(u.prenom, ' ', u.nom) AS destinataire",
            )
            ->from('notification', 'n')
            ->innerJoin('n', 'utilisateur', 'u', 'u.id = n.utilisateur_id')
            ->orderBy('n.cree_le', 'DESC')
            ->addOrderBy('n.id', 'DESC');

        if ($type !== '') {
            $builder->andWhere('n.type = :type')->setParameter('type', $type);
        }
        $condition = match ($status) {
            'lue' => 'n.lue_le IS NOT NULL AND n.masquee_le IS NULL',
            'non_lue' => 'n.lue_le IS NULL AND n.masquee_le IS NULL',
            'masquee' => 'n.masquee_le IS NOT NULL',
            default => null,
        };
        if ($condition !== null) {
            $builder->andWhere($condition);
        }

        $result = $this->paginate($builder, $page);
        foreach ($result['rows'] as &$row) {
            $row['contenu'] = NotificationService::preview($row['type'], $row['contenu']);
        }
        unset($row);

        return $result;
    }

    public function cleanNotifications(): int
    {
        $count = $this->connection->executeStatement('DELETE FROM notification');
        $this->orm->manager()->clear();

        return $count;
    }

    public function notificationTypes(): array
    {
        return $this->connection->fetchFirstColumn('SELECT DISTINCT type FROM notification ORDER BY type');
    }

    private function paginate(\Doctrine\DBAL\Query\QueryBuilder $builder, int $page): array
    {
        $rows = $builder
            ->setFirstResult(($page - 1) * self::PAGE_SIZE)
            ->setMaxResults(self::PAGE_SIZE + 1)
            ->fetchAllAssociative();

        return [
            'rows' => array_slice($rows, 0, self::PAGE_SIZE),
            'page' => $page,
            'more' => count($rows) > self::PAGE_SIZE,
        ];
    }
}
