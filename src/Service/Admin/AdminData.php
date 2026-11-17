<?php

namespace App\Service\Admin;

use App\Service\Notification\NotificationService;
use App\Service\Notification\UniShareMailer;
use Doctrine\DBAL\Connection;

/** Protège le dernier administrateur et anonymise les comptes en conservant les relations métier. */
final class AdminData
{
    private const PROJECT_ID_KEY = 'ade_project_id';
    private const ADMIN_ROLE = 'ROLE_ADMIN';
    private const PAGE_SIZE = 50;

    public function __construct(
        private readonly Connection $connection,
        private readonly NotificationService $notifications,
        private readonly ?UniShareMailer $mail = null,
    ) {}

    public function dashboard(): array
    {
        return $this->connection->fetchAssociative(
            <<<'SQL'
            SELECT
                (SELECT COUNT(*) FROM utilisateur) AS comptes_total,
                (SELECT COUNT(*) FROM utilisateur WHERE suspendu_le IS NOT NULL AND anonymise_le IS NULL) AS comptes_suspendus,
                (SELECT COUNT(*) FROM utilisateur WHERE anonymise_le IS NOT NULL) AS comptes_supprimes,
                (SELECT COUNT(*) FROM utilisateur WHERE email_verifie_le IS NULL AND suspendu_le IS NULL) AS email_a_verifier,
                (SELECT COUNT(*) FROM trajet) AS trajets_total,
                (SELECT COUNT(*) FROM trajet WHERE statut = 'annule') AS trajets_annules,
                (SELECT COUNT(*) FROM reservation WHERE statut = 'active') AS reservations_actives,
                (SELECT COUNT(*) FROM notification WHERE lue_le IS NULL AND masquee_le IS NULL) AS notifications_non_lues,
                (SELECT COUNT(*) FROM calendrier_ade WHERE url_ical_chiffree <> '') AS calendriers_total,
                (SELECT MAX(derniere_reussite_le) FROM calendrier_ade WHERE url_ical_chiffree <> '') AS derniere_sync,
                (SELECT COUNT(*) FROM utilisateur
                 WHERE email_verifie_le IS NOT NULL AND approuve_le IS NOT NULL AND suspendu_le IS NULL) AS comptes_actifs,
                (SELECT COUNT(*) FROM utilisateur
                 WHERE email_verifie_le IS NOT NULL AND approuve_le IS NULL AND suspendu_le IS NULL) AS a_approuver,
                (SELECT COUNT(*) FROM trajet WHERE statut = 'ouvert' AND date_locale >= ?) AS trajets_a_venir,
                (SELECT COUNT(*) FROM calendrier_ade WHERE url_ical_chiffree <> '' AND statut_sync = 'echec') AS erreurs_ade,
                (SELECT COUNT(*) FROM notification) AS notifications
            SQL
            ,
            [$this->today()],
        );
    }

    public function users(string $query, string $status, int $page): array
    {
        $builder = $this->connection
            ->createQueryBuilder()
            ->select(
                'u.id',
                '(u.avatar IS NOT NULL) AS has_avatar',
                'u.nom',
                'u.prenom',
                'u.email',
                'u.role',
                'u.email_verifie_le',
                'u.approuve_le',
                'u.suspendu_le',
                'u.anonymise_le',
                'a.statut_sync',
                'a.derniere_reussite_le',
            )
            ->from('utilisateur', 'u')
            ->leftJoin('u', 'calendrier_ade', 'a', 'a.utilisateur_id = u.id')
            ->orderBy('u.nom')
            ->addOrderBy('u.prenom')
            ->addOrderBy('u.id');

        if ($query !== '') {
            $pattern = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $builder
                ->andWhere("CONCAT(u.prenom, ' ', u.nom, ' ', u.email) LIKE :query ESCAPE '!'")
                ->setParameter('query', $pattern);
        }
        $condition = match ($status) {
            'a_approuver' => 'u.email_verifie_le IS NOT NULL AND u.approuve_le IS NULL AND u.suspendu_le IS NULL',
            'actif' => 'u.email_verifie_le IS NOT NULL AND u.approuve_le IS NOT NULL AND u.suspendu_le IS NULL',
            'suspendu' => 'u.suspendu_le IS NOT NULL AND u.anonymise_le IS NULL',
            'supprime' => 'u.anonymise_le IS NOT NULL',
            'email' => 'u.email_verifie_le IS NULL AND u.suspendu_le IS NULL',
            default => null,
        };
        if ($condition !== null) {
            $builder->andWhere($condition);
        }

        return $this->paginate($builder, $page);
    }

    public function examplesEnabled(): bool
    {
        return (bool) $this->connection->fetchOne(
            "SELECT 1 FROM creneau_cours WHERE uid_ical LIKE 'unishare-demo-%' LIMIT 1",
        );
    }

    public function userCalendar(int $id, int $page): ?array
    {
        $user = $this->connection->fetchAssociative(
            'SELECT u.id, u.prenom, u.nom, u.ade_identifiant, a.statut_sync, a.derniere_reussite_le,
             (a.url_ical_chiffree IS NOT NULL AND a.url_ical_chiffree <> ?) AS has_link
             FROM utilisateur u LEFT JOIN calendrier_ade a ON a.utilisateur_id = u.id WHERE u.id = ?',
            ['', $id],
        );
        if (!$user) {
            return null;
        }
        $builder = $this->connection
            ->createQueryBuilder()
            ->select('c.date_locale', 'c.debut_utc', 'c.fin_utc', 'c.uid_ical')
            ->from('creneau_cours', 'c')
            ->innerJoin('c', 'calendrier_ade', 'a', 'a.id = c.calendrier_id')
            ->where('a.utilisateur_id = :id')
            ->setParameter('id', $id)
            ->orderBy('c.date_locale', 'DESC')
            ->addOrderBy('c.debut_utc');

        return ['calendarUser' => $user, 'listing' => $this->paginate($builder, $page)];
    }

    public function changeUser(int $actorId, int $id, string $action): bool
    {
        $emails = [];
        $changed = $this->connection->transactional(function (Connection $connection) use (
            $actorId,
            $id,
            $action,
            &$emails,
        ): bool {
            // Toutes les modifications de rôle et de suspension verrouillent les mêmes lignes.
            $admins = $connection->fetchAllAssociative(
                'SELECT id, email_verifie_le, approuve_le, suspendu_le FROM utilisateur WHERE role = ? ORDER BY id FOR UPDATE',
                [self::ADMIN_ROLE],
            );
            $activeAdmins = [];
            foreach ($admins as $admin) {
                if ($this->isActive($admin)) {
                    $activeAdmins[] = (int) $admin['id'];
                }
            }
            if (!in_array($actorId, $activeAdmins, true)) {
                throw new AdminOperationException('Votre compte ne peut plus gérer les utilisateurs.');
            }

            $target = $connection->fetchAssociative(
                'SELECT id, role, email_verifie_le, approuve_le, suspendu_le, anonymise_le FROM utilisateur WHERE id = ? FOR UPDATE',
                [$id],
            );
            if ($target === false) {
                throw new AdminOperationException('Ce compte est introuvable.');
            }

            if (in_array($action, ['suspendre', 'retrograder', 'anonymiser'], true)) {
                if ($id === $actorId) {
                    throw new AdminOperationException(
                        'Vous ne pouvez pas retirer vos propres droits d’administration.',
                    );
                }
                if ($activeAdmins === [$id]) {
                    throw new AdminOperationException('Le dernier compte administrateur actif doit rester accessible.');
                }
            }

            if ($target['anonymise_le'] !== null) {
                throw new AdminOperationException('Un compte supprimé ne peut plus être modifié.');
            }

            if ($action === 'anonymiser') {
                $emails = $this->cancelFutureActivities($id);
                $connection->update(
                    'utilisateur',
                    [
                        'prenom' => 'Utilisateur',
                        'nom' => 'Supprimé',
                        'email' => 'supprime-' . $id . '-' . bin2hex(random_bytes(8)) . '@unishare.invalid',
                        'mot_de_passe_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                        'role' => 'ROLE_ENSEIGNANT',
                        'suspendu_le' => gmdate('Y-m-d H:i:s'),
                        'anonymise_le' => gmdate('Y-m-d H:i:s'),
                        'ade_identifiant' => null,
                        'avatar' => null,
                        'avatar_mime' => null,
                        'notifications_email' => 0,
                    ],
                    ['id' => $id],
                );
                $connection->delete('calendrier_ade', ['utilisateur_id' => $id]);
                $connection->delete('jeton_compte', ['utilisateur_id' => $id]);
                $connection->delete('changement_email', ['utilisateur_id' => $id]);
                $connection->delete('notification', ['utilisateur_id' => $id]);
                $connection->executeStatement(
                    "UPDATE notification SET acteur_id = NULL, contenu = CASE type
                     WHEN 'reservation' THEN 'Un enseignant a rejoint votre covoiturage.'
                     WHEN 'reservation_annulee' THEN 'Un enseignant a quitté votre covoiturage.'
                     ELSE 'Un enseignant a effectué une action sur un covoiturage.' END
                     WHERE acteur_id = ?",
                    [$id],
                );

                return true;
            }

            if ($action === 'approuver' && ($target['email_verifie_le'] === null || $target['suspendu_le'] !== null)) {
                throw new AdminOperationException(
                    'Le courriel doit être vérifié et le compte doit être réactivé avant l’approbation.',
                );
            }
            if ($action === 'promouvoir' && !$this->isActive($target)) {
                throw new AdminOperationException('Seul un compte actif peut devenir administrateur.');
            }

            $sql = match ($action) {
                'approuver'
                    => 'UPDATE utilisateur SET approuve_le = UTC_TIMESTAMP() WHERE id = ? AND approuve_le IS NULL',
                'suspendre'
                    => 'UPDATE utilisateur SET suspendu_le = UTC_TIMESTAMP() WHERE id = ? AND suspendu_le IS NULL',
                'reactiver' => 'UPDATE utilisateur SET suspendu_le = NULL WHERE id = ? AND suspendu_le IS NOT NULL',
                'promouvoir' => "UPDATE utilisateur SET role = 'ROLE_ADMIN' WHERE id = ? AND role = 'ROLE_ENSEIGNANT'",
                'retrograder' => "UPDATE utilisateur SET role = 'ROLE_ENSEIGNANT' WHERE id = ? AND role = 'ROLE_ADMIN'",
                default => throw new AdminOperationException('Cette action est inconnue.'),
            };

            return $connection->executeStatement($sql, [$id]) > 0;
        });
        foreach ($emails as [$recipients, $message]) {
            $this->sendParticipants($recipients, $message);
        }

        return $changed;
    }

    public function trips(string $date, string $direction, string $status, int $page): array
    {
        $builder = $this->connection
            ->createQueryBuilder()
            ->select(
                't.id',
                'u.id AS conducteur_id',
                '(u.avatar IS NOT NULL) AS has_avatar',
                't.date_locale',
                't.sens',
                't.heure_depart',
                't.capacite',
                't.statut',
                "CONCAT(u.prenom, ' ', u.nom) AS conducteur",
                "(SELECT COUNT(*) FROM reservation r WHERE r.trajet_id = t.id AND r.statut = 'active') AS places_occupees",
            )
            ->from('trajet', 't')
            ->innerJoin('t', 'utilisateur', 'u', 'u.id = t.conducteur_id')
            ->orderBy('t.date_locale', 'DESC')
            ->addOrderBy('t.heure_depart')
            ->addOrderBy('t.id');

        foreach (['date_locale' => $date, 'sens' => $direction, 'statut' => $status] as $column => $value) {
            if ($value !== '') {
                $builder->andWhere('t.' . $column . ' = :' . $column)->setParameter($column, $value);
            }
        }

        return $this->paginate($builder, $page);
    }

    public function crew(int $id): ?array
    {
        $trip = $this->connection->fetchAssociative(
            <<<'SQL'
            SELECT t.id, u.id AS conducteur_id, (u.avatar IS NOT NULL) AS has_avatar, t.date_locale, t.sens, t.heure_depart, t.capacite, t.statut,
                   CONCAT(u.prenom, ' ', u.nom) AS conducteur
            FROM trajet t
            INNER JOIN utilisateur u ON u.id = t.conducteur_id
            WHERE t.id = ?
            SQL
            ,
            [$id],
        );

        if ($trip === false) {
            return null;
        }

        return [
            'trip' => $trip,
            'passengers' => $this->connection->fetchAllAssociative(
                <<<'SQL'
                SELECT u.id AS utilisateur_id, (u.avatar IS NOT NULL) AS has_avatar, CONCAT(u.prenom, ' ', u.nom) AS passager, r.statut
                FROM reservation r
                INNER JOIN utilisateur u ON u.id = r.passager_id
                WHERE r.trajet_id = ?
                ORDER BY u.nom, u.prenom, r.id
                SQL
                ,
                [$id],
            ),
        ];
    }

    public function cancelTrip(int $id): bool
    {
        $result = $this->connection->transactional(function (Connection $connection) use ($id): ?array {
            $trip = $connection->fetchAssociative(
                'SELECT conducteur_id, date_locale, sens, statut FROM trajet WHERE id = ? FOR UPDATE',
                [$id],
            );
            if ($trip === false) {
                throw new AdminOperationException('Ce trajet est introuvable.');
            }
            if ($trip['statut'] === 'annule') {
                return null;
            }

            $recipients = [(int) $trip['conducteur_id']];
            foreach (
                $connection->fetchFirstColumn(
                    "SELECT passager_id FROM reservation WHERE trajet_id = ? AND statut = 'active' FOR UPDATE",
                    [$id],
                )
                as $passenger
            ) {
                $recipients[] = (int) $passenger;
            }

            $connection->executeStatement("UPDATE trajet SET statut = 'annule' WHERE id = ?", [$id]);
            $connection->executeStatement(
                "UPDATE reservation SET statut = 'annulee', annule_le = UTC_TIMESTAMP() WHERE trajet_id = ? AND statut = 'active'",
                [$id],
            );

            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $trip['date_locale']);
            $message = sprintf(
                'Le trajet %s du %s a été annulé par l’administration.',
                $trip['sens'],
                $date->format('d/m/Y'),
            );
            foreach (array_unique($recipients) as $recipient) {
                $this->notifications->publish($recipient, 'trajet_annule', $message);
            }

            return [array_unique($recipients), $message];
        });
        if ($result === null) {
            return false;
        }

        [$recipients, $message] = $result;
        $this->sendParticipants($recipients, $message);

        return true;
    }

    public function editTrip(int $id, string $date, string $direction, string $time, int $capacity): void
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (
            !$parsed ||
            $parsed->format('Y-m-d') !== $date ||
            !in_array($direction, ['aller', 'retour'], true) ||
            preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time) !== 1 ||
            $capacity < 1 ||
            $capacity > 8
        ) {
            throw new AdminOperationException('Vérifiez la date, le sens, l’heure et le nombre de places (1 à 8).');
        }
        $snapshot = $this->connection->fetchAssociative('SELECT conducteur_id FROM trajet WHERE id = ?', [$id]);
        if (!$snapshot) {
            throw new AdminOperationException('Ce trajet est introuvable.');
        }
        $participantIds = $this->connection->fetchFirstColumn(
            "SELECT passager_id FROM reservation WHERE trajet_id = ? AND statut = 'active' ORDER BY passager_id",
            [$id],
        );
        $participantIds[] = $snapshot['conducteur_id'];
        $participantIds = array_values(array_unique(array_map('intval', $participantIds)));
        sort($participantIds);
        $recipients = $this->connection->transactional(function (Connection $db) use (
            $id,
            $date,
            $direction,
            $time,
            $capacity,
            $participantIds,
        ): array {
            foreach ($participantIds as $userId) {
                $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$userId]);
            }
            $trip = $db->fetchAssociative('SELECT conducteur_id, statut FROM trajet WHERE id = ? FOR UPDATE', [$id]);
            if (!$trip || $trip['statut'] !== 'ouvert') {
                throw new AdminOperationException('Seul un trajet ouvert peut être modifié.');
            }
            $passengers = $db->fetchFirstColumn(
                "SELECT passager_id FROM reservation WHERE trajet_id = ? AND statut = 'active' ORDER BY passager_id FOR UPDATE",
                [$id],
            );
            if (count($passengers) > $capacity) {
                throw new AdminOperationException('La capacité doit couvrir les places déjà réservées.');
            }
            $recipients = array_values(
                array_unique([(int) $trip['conducteur_id'], ...array_map('intval', $passengers)]),
            );
            sort($recipients);
            if ($recipients !== $participantIds) {
                throw new AdminOperationException(
                    'Les participants ont changé. Rechargez le trajet avant de le modifier.',
                );
            }
            foreach ($recipients as $userId) {
                $conflict = $db->fetchOne(
                    "SELECT t.id FROM trajet t
                     LEFT JOIN reservation r ON r.trajet_id = t.id AND r.passager_id = ? AND r.statut = 'active'
                     WHERE t.id <> ? AND t.date_locale = ? AND t.sens = ? AND t.statut = 'ouvert'
                       AND (t.conducteur_id = ? OR r.id IS NOT NULL) LIMIT 1",
                    [$userId, $id, $date, $direction, $userId],
                );
                if ($conflict !== false) {
                    throw new AdminOperationException(
                        'Un participant a déjà un covoiturage pour cette date et ce sens.',
                    );
                }
            }
            $db->update(
                'trajet',
                ['date_locale' => $date, 'sens' => $direction, 'heure_depart' => $time, 'capacite' => $capacity],
                ['id' => $id],
            );
            foreach ($recipients as $userId) {
                $this->notifications->publish(
                    $userId,
                    'trajet_modifie',
                    'Votre covoiturage du ' . $date . ' a été modifié. Consultez les nouveaux horaires.',
                );
            }

            return $recipients;
        });
        $this->sendParticipants(
            $recipients,
            'Le covoiturage du ' . $date . ' a été modifié. Consultez les horaires avant votre départ.',
        );
    }

    public function deleteTrip(int $id): void
    {
        $this->connection->transactional(static function (Connection $db) use ($id): void {
            $status = $db->fetchOne('SELECT statut FROM trajet WHERE id = ? FOR UPDATE', [$id]);
            if ($status !== 'annule') {
                throw new AdminOperationException('Annulez le trajet avant de le supprimer.');
            }
            $db->delete('reservation', ['trajet_id' => $id]);
            $db->delete('trajet', ['id' => $id]);
        });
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

        return $this->paginate($builder, $page);
    }

    public function cleanNotifications(): int
    {
        return $this->connection->executeStatement('DELETE FROM notification');
    }

    public function notificationTypes(): array
    {
        return $this->connection->fetchFirstColumn('SELECT DISTINCT type FROM notification ORDER BY type');
    }

    public function projectId(): string
    {
        return (string) $this->connection->fetchOne('SELECT valeur FROM parametre WHERE cle = ?', [
            self::PROJECT_ID_KEY,
        ]);
    }

    public function changeProjectId(string $projectId): void
    {
        if ($projectId === '') {
            $this->connection->delete('parametre', ['cle' => self::PROJECT_ID_KEY]);

            return;
        }
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $projectId) !== 1) {
            throw new AdminOperationException('Le projectId ADE doit être un entier positif de 20 chiffres maximum.');
        }

        $this->connection->executeStatement(
            'INSERT INTO parametre (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)',
            [self::PROJECT_ID_KEY, $projectId],
        );
    }

    private function cancelFutureActivities(int $userId): array
    {
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->format('Y-m-d H:i:s');
        $trips = $this->connection->fetchAllAssociative(
            "SELECT t.id, t.conducteur_id, t.date_locale, t.sens
             FROM trajet t
             WHERE t.statut = 'ouvert' AND CONCAT(t.date_locale, ' ', t.heure_depart) >= ?
               AND (t.conducteur_id = ? OR EXISTS (
                 SELECT 1 FROM reservation r WHERE r.trajet_id = t.id AND r.passager_id = ? AND r.statut = 'active'
               ))
             ORDER BY t.id FOR UPDATE",
            [$now, $userId, $userId],
        );
        $emails = [];
        foreach ($trips as $trip) {
            if ((int) $trip['conducteur_id'] === $userId) {
                $recipients = array_map(
                    'intval',
                    $this->connection->fetchFirstColumn(
                        "SELECT passager_id FROM reservation WHERE trajet_id = ? AND statut = 'active' FOR UPDATE",
                        [$trip['id']],
                    ),
                );
                $this->connection->update('trajet', ['statut' => 'annule'], ['id' => $trip['id']]);
                $this->connection->executeStatement(
                    "UPDATE reservation SET statut = 'annulee', annule_le = UTC_TIMESTAMP() WHERE trajet_id = ? AND statut = 'active'",
                    [$trip['id']],
                );
                $type = 'trajet_annule';
                $message =
                    'Le trajet ' .
                    $trip['sens'] .
                    ' du ' .
                    $trip['date_locale'] .
                    ' a été annulé car le compte du conducteur a été supprimé.';
            } else {
                $recipients = [(int) $trip['conducteur_id']];
                $this->connection->executeStatement(
                    "UPDATE reservation SET statut = 'annulee', annule_le = UTC_TIMESTAMP() WHERE trajet_id = ? AND passager_id = ? AND statut = 'active'",
                    [$trip['id'], $userId],
                );
                $type = 'reservation_annulee';
                $message =
                    'Un passager a quitté le trajet ' .
                    $trip['sens'] .
                    ' du ' .
                    $trip['date_locale'] .
                    ' après la suppression de son compte.';
            }
            $recipients = array_values(array_diff(array_unique($recipients), [$userId]));
            foreach ($recipients as $recipient) {
                $this->notifications->publish($recipient, $type, $message);
            }
            $emails[] = [$recipients, $message];
        }

        return $emails;
    }

    private function sendParticipants(array $recipients, string $message): void
    {
        if ($this->mail === null) {
            return;
        }
        foreach (array_unique($recipients) as $recipient) {
            $email = $this->connection->fetchOne(
                'SELECT email FROM utilisateur WHERE id = ? AND email_verifie_le IS NOT NULL
                 AND notifications_email = 1 AND suspendu_le IS NULL',
                [$recipient],
            );
            if ($email !== false) {
                $this->mail->send($email, 'Votre covoiturage UniShare', $message);
            }
        }
    }

    private function isActive(array $user): bool
    {
        return $user['email_verifie_le'] !== null && $user['approuve_le'] !== null && $user['suspendu_le'] === null;
    }

    private function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->format('Y-m-d');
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
