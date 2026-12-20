<?php

namespace App\Service\Common;

use Doctrine\DBAL\Connection;

final class HistoryPage
{
    private const SIZE = 50;

    /** @return array{page: int, more: bool, rows: list<array<string, mixed>>} */
    public static function fetch(Connection $database, string $sql, array $parameters, mixed $requested): array
    {
        $page =
            filter_var($requested, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, self::SIZE)],
            ]) ?:
            1;
        $query = $sql . ' LIMIT ' . (self::SIZE + 1);
        $rows = $database->fetchAllAssociative($query . ' OFFSET ' . ($page - 1) * self::SIZE, $parameters);
        // Une suppression peut avoir fait disparaître la dernière page.
        if ($page > 1 && !$rows) {
            $page = 1;
            $rows = $database->fetchAllAssociative($query, $parameters);
        }

        return ['page' => $page, 'more' => count($rows) > self::SIZE, 'rows' => array_slice($rows, 0, self::SIZE)];
    }
}
