<?php

namespace App\Service\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/** Conserve les tableaux métier et utilise les repositories pour la persistance. */
final class OrmStore
{
    private const ENTITIES = [
        'utilisateur' => \App\Entity\Utilisateur::class,
        'jeton_compte' => \App\Entity\JetonCompte::class,
        'jeton_finalisation' => \App\Entity\JetonFinalisation::class,
        'calendrier_ade' => \App\Entity\CalendrierAde::class,
        'creneau_cours' => \App\Entity\CreneauCours::class,
        'trajet' => \App\Entity\Trajet::class,
        'reservation' => \App\Entity\Reservation::class,
        'push_subscription' => \App\Entity\PushSubscription::class,
        'push_outbox' => \App\Entity\PushOutbox::class,
        'notification' => \App\Entity\Notification::class,
        'parametre' => \App\Entity\Parametre::class,
        'changement_email' => \App\Entity\ChangementEmail::class,
    ];

    private int $exclusiveDepth = 0;

    public function __construct(private readonly ManagerRegistry $registry) {}

    public function manager(): EntityManagerInterface
    {
        return $this->registry->getManager();
    }

    public function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    public function transactional(callable $operation): mixed
    {
        $connection = $this->connection();
        $outermost = !$connection->isTransactionActive();
        $deadlock = null;
        try {
            return $connection->transactional(static function (Connection $db) use ($operation, &$deadlock): mixed {
                try {
                    return $operation($db);
                } catch (DeadlockException $error) {
                    $deadlock = $error;
                    throw $error;
                }
            });
        } catch (\Throwable $error) {
            // MariaDB annule aussi les savepoints après un interblocage.
            if ($deadlock !== null && $outermost && $connection->isTransactionActive()) {
                $connection->close();
                if ($this->exclusiveDepth > 0) {
                    $deadlock = new ConnectionLost($deadlock->getPrevious(), $deadlock->getQuery());
                }
            }
            $this->recover();
            throw $deadlock ?? $error;
        }
    }

    public function transactionalWithRetry(callable $operation): mixed
    {
        // Une transaction englobante doit reprendre elle-même après un interblocage.
        $nested = $this->connection()->isTransactionActive();
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $this->transactional($operation);
            } catch (RetryableException $error) {
                if ($nested || $attempt >= 3) {
                    throw $error;
                }
            }
        }
    }

    public function entities(string $table, array $criteria = [], array $order = []): array
    {
        $em = $this->manager();
        $class = self::ENTITIES[$table];
        $metadata = $em->getClassMetadata($class);
        foreach ($criteria as $column => $value) {
            $field = $this->field($metadata, $column);
            if ($value !== null && $metadata->hasAssociation($field) && !is_object($value)) {
                $value = $em->getReference($metadata->getAssociationTargetClass($field), $value);
            }
            $criteria[$column] = $value;
        }
        $builder = $em->getRepository($class)->createQueryBuilder('e');
        foreach ($criteria as $column => $value) {
            $field = $this->field($metadata, $column);
            if ($value === null) {
                $builder->andWhere('e.' . $field . ' IS NULL');
            } else {
                $builder->andWhere('e.' . $field . ' = :' . $field)->setParameter($field, $value);
            }
        }
        foreach ($order as $column => $direction) {
            $field = $this->field($metadata, $column);
            $builder->addOrderBy('e.' . $field, $direction);
        }

        // Les requêtes de verrouillage DBAL peuvent avoir observé une version plus récente.
        return $builder->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    public function rows(string $table, array $criteria = [], array $order = []): array
    {
        return array_map($this->row(...), $this->entities($table, $criteria, $order));
    }

    public function one(string $table, array $criteria): ?array
    {
        $entity = $this->entities($table, $criteria)[0] ?? null;

        return $entity ? $this->row($entity) : null;
    }

    public function insert(string $table, array $data): object
    {
        $class = self::ENTITIES[$table];
        $entity = new $class();
        $this->assign($entity, $data);
        $this->manager()->persist($entity);
        $this->flush();

        return $entity;
    }

    public function update(string $table, array $data, array $criteria): int
    {
        $entities = $this->entities($table, $criteria);
        foreach ($entities as $entity) {
            $this->assign($entity, $data);
        }
        $this->flush();

        return count($entities);
    }

    public function save(string $table, array $criteria, array $data): object
    {
        $db = $this->connection();
        $metadata = $this->manager()->getClassMetadata(self::ENTITIES[$table]);
        $values = $data + $criteria;
        foreach ($metadata->fieldMappings as $mapping) {
            if (
                !$mapping->nullable &&
                !$mapping->id &&
                !isset($mapping->options['default']) &&
                !array_key_exists($mapping->columnName, $values)
            ) {
                $existing = $this->one($table, $criteria);
                if ($existing !== null) {
                    $values[$mapping->columnName] = $existing[$mapping->columnName];
                }
            }
        }
        $types = [];
        foreach ($values as $column => &$value) {
            $field = $this->field($metadata, $column);
            $type = $metadata->hasAssociation($field) ? 'integer' : $metadata->getTypeOfField($field);
            if (
                $value !== null &&
                in_array($type, ['utc_datetime_immutable', 'date_immutable', 'time_immutable'], true) &&
                !($value instanceof \DateTimeImmutable)
            ) {
                $value = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
            }
            $types[] = $type;
        }
        unset($value);
        $columns = array_map($db->quoteIdentifier(...), array_keys($values));
        $updates = array_map(
            static fn(string $column): string => $column . ' = VALUES(' . $column . ')',
            array_map($db->quoteIdentifier(...), array_keys($data)),
        );
        $db->executeStatement(
            'INSERT INTO ' .
                $db->quoteIdentifier($table) .
                ' (' .
                implode(', ', $columns) .
                ') VALUES (' .
                implode(', ', array_fill(0, count($values), '?')) .
                ') ON DUPLICATE KEY UPDATE ' .
                implode(', ', $updates),
            array_values($values),
            $types,
        );

        return $this->entities($table, $criteria)[0];
    }

    public function insertMany(string $table, array $rows): void
    {
        $class = self::ENTITIES[$table];
        foreach (array_chunk($rows, 100) as $batch) {
            foreach ($batch as $data) {
                $entity = new $class();
                $this->assign($entity, $data);
                $this->manager()->persist($entity);
            }
            $this->flush();
            $this->manager()->clear();
        }
    }

    public function exclusive(string $scope, callable $operation): mixed
    {
        $db = $this->connection();
        $name = hash('sha256', $db->getDatabase() . ':' . $scope);
        if ((int) $db->fetchOne('SELECT GET_LOCK(?, 0)', [$name]) !== 1) {
            return null;
        }
        ++$this->exclusiveDepth;
        try {
            return $operation();
        } finally {
            --$this->exclusiveDepth;
            if ($db->isConnected()) {
                try {
                    $db->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
                } catch (ConnectionLost) {
                    // La fermeture de la session libère le verrou.
                }
            }
        }
    }

    public function delete(string $table, array $criteria = []): int
    {
        $entities = $this->entities($table, $criteria);
        foreach ($entities as $entity) {
            $this->manager()->remove($entity);
        }
        $this->flush();

        // Les cascades SQL peuvent avoir supprimé des entités déjà chargées.
        $this->manager()->clear();

        return count($entities);
    }

    public function row(object $entity): array
    {
        $metadata = $this->manager()->getClassMetadata($entity::class);
        $row = [];
        foreach ($metadata->getFieldNames() as $field) {
            $value = $metadata->getFieldValue($entity, $field);
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format(
                    match ($metadata->getTypeOfField($field)) {
                        'date_immutable' => 'Y-m-d',
                        'time_immutable' => 'H:i:s',
                        default => 'Y-m-d H:i:s',
                    },
                );
            }
            $row[$metadata->getColumnName($field)] = $value;
        }
        foreach ($metadata->getAssociationNames() as $field) {
            $value = $metadata->getFieldValue($entity, $field);
            $association = $metadata->getAssociationMapping($field);
            $row[$association->joinColumns[0]->name] =
                $value === null
                    ? null
                    : $this->manager()->getClassMetadata($value::class)->getIdentifierValues($value)['id'];
        }

        return $row;
    }

    private function assign(object $entity, array $data): void
    {
        $em = $this->manager();
        $metadata = $em->getClassMetadata($entity::class);
        foreach ($data as $column => $value) {
            $field = $this->field($metadata, $column);
            if ($value !== null && $metadata->hasAssociation($field)) {
                $value = is_object($value)
                    ? $value
                    : $em->getReference($metadata->getAssociationTargetClass($field), $value);
            } elseif ($value !== null) {
                $type = $metadata->getTypeOfField($field);
                if (
                    in_array($type, ['date_immutable', 'utc_datetime_immutable', 'time_immutable'], true) &&
                    !($value instanceof \DateTimeImmutable)
                ) {
                    $value = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
                } elseif ($type === 'boolean') {
                    $value = (bool) $value;
                } elseif (in_array($type, ['integer', 'smallint'], true)) {
                    $value = (int) $value;
                }
            }
            $metadata->setFieldValue($entity, $field, $value);
        }
    }

    private function flush(): void
    {
        try {
            $this->manager()->flush();
        } catch (\Throwable $error) {
            $this->recover();
            throw $error;
        }
    }

    private function recover(): void
    {
        // Le manager fermé par un flush échoué garde la connexion partagée du registre.
        if (!$this->manager()->isOpen()) {
            $this->registry->resetManager();
        } else {
            $this->manager()->clear();
        }
    }

    private function field(\Doctrine\ORM\Mapping\ClassMetadata $metadata, string $column): string
    {
        foreach ($metadata->getAssociationNames() as $field) {
            if ($metadata->getAssociationMapping($field)->joinColumns[0]->name === $column) {
                return $field;
            }
        }

        return $metadata->getFieldForColumn($column);
    }
}
