<?php

namespace App\Service\Notification;

use App\Security\User;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\RetryableException;
use Psr\Log\LoggerInterface;

/** Une tentative revendiquée avant SMTP ne peut jamais être rejouée sans refus explicite. */
final class RideMailQueue
{
    private const MAX_ATTEMPTS = 5;
    private const BATCH_LIMIT = 20;
    private const MAINTENANCE_LIMIT = 100;
    private const START_BUDGET = 35_000_000_000;
    private const COUNTERS = [
        'sent' => 0,
        'retry' => 0,
        'rejected' => 0,
        'uncertain' => 0,
        'expired' => 0,
        'skipped' => 0,
    ];

    public function __construct(
        private readonly OrmStore $orm,
        private readonly UniShareMailer $mailer,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /** @param list<int|null> $ids */
    public function deliverCommitted(array $ids): void
    {
        $db = $this->orm->connection();
        if ($db->isTransactionActive()) {
            return;
        }
        foreach ($ids as $id) {
            if ($id === null) {
                continue;
            }
            try {
                $this->deliver($db, $id);
            } catch (Exception | RetryableException) {
                $this->logger?->warning('Une tentative de courriel de covoiturage n’a pas pu être traitée.');
            }
        }
    }

    public function run(): array
    {
        $db = $this->orm->connection();
        if ($db->isTransactionActive()) {
            throw new \LogicException('Le worker doit être exécuté après commit.');
        }

        return $this->orm->exclusive('ride-mail-worker', function () use ($db): array {
            $deadline = hrtime(true) + self::START_BUDGET;
            $originalTimeout = (int) $db->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
            $db->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                return $this->runBatch($db, $deadline);
            } finally {
                if ($db->isConnected()) {
                    $db->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . $originalTimeout);
                }
            }
        }) ?? self::COUNTERS;
    }

    private function runBatch(Connection $db, int|float $deadline): array
    {
        $stats = self::COUNTERS;
        $stats['uncertain'] = $db->executeStatement(
            "UPDATE ride_mail_outbox SET etat = 'incertain'
             WHERE etat = 'en_cours' AND commence_le <= UTC_TIMESTAMP() - INTERVAL 5 MINUTE
             ORDER BY commence_le LIMIT " . self::MAINTENANCE_LIMIT,
        );
        $stats['expired'] = $db->executeStatement(
            "DELETE FROM ride_mail_outbox WHERE etat <> 'en_cours' AND cree_le <= UTC_TIMESTAMP() - INTERVAL 24 HOUR
             ORDER BY cree_le LIMIT " . self::MAINTENANCE_LIMIT,
        );
        $ids = $db->fetchFirstColumn(
            "SELECT notification_id FROM ride_mail_outbox WHERE etat = 'en_attente'
             AND disponible_le <= UTC_TIMESTAMP() AND cree_le > UTC_TIMESTAMP() - INTERVAL 24 HOUR
             ORDER BY disponible_le, notification_id LIMIT " . self::BATCH_LIMIT,
        );
        foreach ($ids as $id) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            try {
                $outcome = $this->deliver($db, (int) $id);
                if ($outcome !== null) {
                    ++$stats[$outcome];
                }
            } catch (RetryableException) {
                $this->logger?->warning('Un courriel de covoiturage reste bloqué en base.');
            }
        }

        return $stats;
    }

    private function deliver(Connection $db, int $id): ?string
    {
        $claimed = $db->executeStatement(
            "UPDATE ride_mail_outbox SET etat = 'en_cours', commence_le = UTC_TIMESTAMP(), tentatives = tentatives + 1
             WHERE notification_id = ? AND etat = 'en_attente' AND disponible_le <= UTC_TIMESTAMP()
             AND cree_le > UTC_TIMESTAMP() - INTERVAL 24 HOUR AND tentatives < ?",
            [$id, self::MAX_ATTEMPTS],
        );
        if ($claimed !== 1) {
            return null;
        }
        $row = $db->fetchAssociative(
            "SELECT u.email, n.contenu, n.acteur_id, n.cree_le, m.debut_contenu, m.tentatives
             FROM ride_mail_outbox m JOIN notification n ON n.id = m.notification_id
             JOIN utilisateur u ON u.id = n.utilisateur_id
             WHERE m.notification_id = ? AND m.etat = 'en_cours' AND u.notifications_email = 1
             AND u.email_verifie_le IS NOT NULL AND u.approuve_le IS NOT NULL
             AND u.suspendu_le IS NULL AND u.anonymise_le IS NULL",
            [$id],
        );
        if ($row === false || User::isDemoAddress(mb_strtolower(trim($row['email'])))) {
            $db->delete('ride_mail_outbox', ['notification_id' => $id, 'etat' => 'en_cours']);

            return 'skipped';
        }
        // Le préfixe de l'historique ne s'applique plus si le texte a été anonymisé.
        $message =
            $row['acteur_id'] === null ? $row['contenu'] : mb_substr($row['contenu'], (int) $row['debut_contenu']);
        $attempt = (int) $row['tentatives'];
        if ($attempt > 1) {
            $occurredAt = new \DateTimeImmutable($row['cree_le'], new \DateTimeZone('UTC'));
            $message .=
                ' Action enregistrée le ' .
                $occurredAt->setTimezone(new \DateTimeZone('Europe/Paris'))->format('d/m/Y à H:i') .
                '.';
        }
        try {
            $outcome = $this->mailer->sendRideNotification($row['email'], $message);
        } catch (\Throwable) {
            $outcome = MailDeliveryOutcome::Uncertain;
        }
        if ($outcome === MailDeliveryOutcome::Uncertain) {
            $db->update('ride_mail_outbox', ['etat' => 'incertain'], ['notification_id' => $id, 'etat' => 'en_cours']);

            return 'uncertain';
        }
        if ($outcome === MailDeliveryOutcome::Retryable && $attempt < self::MAX_ATTEMPTS) {
            $rescheduled = $db->executeStatement(
                "UPDATE ride_mail_outbox SET etat = 'en_attente', commence_le = NULL,
                 disponible_le = UTC_TIMESTAMP() + INTERVAL ? SECOND WHERE notification_id = ? AND etat = 'en_cours'",
                [60 * 2 ** ($attempt - 1), $id],
            );

            return $rescheduled === 1 ? 'retry' : 'skipped';
        }
        $db->delete('ride_mail_outbox', ['notification_id' => $id, 'etat' => 'en_cours']);

        return match ($outcome) {
            MailDeliveryOutcome::Sent => 'sent',
            MailDeliveryOutcome::Skipped => 'skipped',
            default => 'rejected',
        };
    }
}
