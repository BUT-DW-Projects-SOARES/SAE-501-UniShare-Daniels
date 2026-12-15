<?php

namespace App\Service\Admin;

use App\Security\User;
use App\Service\Covoiturage\RideService;
use App\Service\Notification\NotificationService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;

/** Protège le dernier administrateur et anonymise les comptes en conservant les relations métier. */
final class AdminUserService
{
    private const ADMIN_ROLE = 'ROLE_ADMIN';
    private const PAGE_SIZE = 50;
    private readonly Connection $connection;

    public function __construct(
        private readonly OrmStore $orm,
        private readonly NotificationService $notifications,
        private readonly RideService $rides,
    ) {
        $this->connection = $orm->connection();
    }

    public function users(string $query, string $status, int $page, ?bool $demo = null): array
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

        if ($demo !== null) {
            $demoFilter = '(u.email IN (:demoTeachers) OR u.email LIKE :demoDomain)';
            $builder
                ->andWhere($demo ? $demoFilter : 'NOT ' . $demoFilter)
                ->setParameter('demoTeachers', User::DEMO_TEACHER_ADDRESSES, ArrayParameterType::STRING)
                ->setParameter('demoDomain', '%@' . User::DEMO_FIXTURE_DOMAIN);
        }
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

        $listing = $this->paginate($builder, $page);
        foreach ($listing['rows'] as &$user) {
            $user['is_demo_teacher'] = User::isDemoTeacherAddress($user['email']);
        }

        return $listing;
    }

    public function userCalendar(int $id, int $page): ?array
    {
        $user = $this->connection->fetchAssociative(
            'SELECT u.id, u.prenom, u.nom, (u.avatar IS NOT NULL) AS has_avatar, u.ade_identifiant, a.statut_sync, a.derniere_reussite_le,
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
        return $this->orm->transactionalWithRetry(function (Connection $connection) use ($actorId, $id, $action): bool {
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
                'SELECT id, email, role, email_verifie_le, approuve_le, suspendu_le, anonymise_le FROM utilisateur WHERE id = ? FOR UPDATE',
                [$id],
            );
            if ($target === false) {
                throw new AdminOperationException('Ce compte est introuvable.');
            }
            if (User::isDemoTeacherAddress($target['email'])) {
                throw new AdminOperationException('Les comptes de démo sont gérés dans Configuration → Exemples.');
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

            if (in_array($action, ['anonymiser', 'suspendre'], true)) {
                $this->orm->update('utilisateur', ['notifications_push' => 0], ['id' => $id]);
                $this->orm->delete('push_subscription', ['utilisateur_id' => $id]);
                $connection->delete('changement_email_envoi', ['utilisateur_id' => $id]);
                $this->notifications->discardPendingRideMail($id);
            }

            if ($action === 'anonymiser') {
                $this->cancelFutureActivities($id);
                $this->orm->update(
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
                        'presence_iut_jusqua' => null,
                        'presence_lieu' => null,
                        'historique_trajets_masque_jusqua' => null,
                    ],
                    ['id' => $id],
                );
                $this->orm->delete('calendrier_ade', ['utilisateur_id' => $id]);
                $this->orm->delete('jeton_compte', ['utilisateur_id' => $id]);
                $this->orm->delete('changement_email', ['utilisateur_id' => $id]);
                $this->orm->update('trajet', ['note' => null, 'auteur_note_id' => null], ['auteur_note_id' => $id]);
                $this->orm->delete('notification', ['utilisateur_id' => $id]);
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

            if ($action === 'suspendre' && $target['suspendu_le'] === null) {
                $this->cancelFutureActivities($id, 'suspension');
            }

            $change = match ($action) {
                'approuver' => $target['approuve_le'] === null ? ['approuve_le' => gmdate('Y-m-d H:i:s')] : [],
                'suspendre' => $target['suspendu_le'] === null ? ['suspendu_le' => gmdate('Y-m-d H:i:s')] : [],
                'reactiver' => $target['suspendu_le'] !== null ? ['suspendu_le' => null] : [],
                'promouvoir' => $target['role'] === 'ROLE_ENSEIGNANT' ? ['role' => 'ROLE_ADMIN'] : [],
                'retrograder' => $target['role'] === 'ROLE_ADMIN' ? ['role' => 'ROLE_ENSEIGNANT'] : [],
                default => throw new AdminOperationException('Cette action est inconnue.'),
            };

            return $change !== [] && $this->orm->update('utilisateur', $change, ['id' => $id]) > 0;
        });
    }

    private function cancelFutureActivities(int $userId, string $reason = 'suppression'): void
    {
        $now = $this->rides->now();
        $trips = $this->connection->fetchAllAssociative(
            "SELECT t.id, t.conducteur_id, t.date_locale, t.sens, t.heure_depart
             FROM trajet t
             WHERE t.statut = 'ouvert' AND t.date_locale >= ?
               AND (t.conducteur_id = ? OR EXISTS (
                 SELECT 1 FROM reservation r WHERE r.trajet_id = t.id AND r.passager_id = ? AND r.statut IN ('active', 'invitee')
               ))
             ORDER BY t.id FOR UPDATE",
            [$now->format('Y-m-d'), $userId, $userId],
        );
        foreach ($trips as $trip) {
            if (!$this->rides->isUpcoming($trip['date_locale'], $trip['heure_depart'], $now)) {
                continue;
            }
            if ((int) $trip['conducteur_id'] === $userId) {
                $recipients = array_map(
                    'intval',
                    $this->connection->fetchFirstColumn(
                        "SELECT passager_id FROM reservation WHERE trajet_id = ? AND statut IN ('active', 'invitee') FOR UPDATE",
                        [$trip['id']],
                    ),
                );
                $this->orm->update('trajet', ['statut' => 'annule'], ['id' => $trip['id']]);
                foreach (['active', 'invitee'] as $status) {
                    $this->orm->update(
                        'reservation',
                        ['statut' => 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
                        ['trajet_id' => $trip['id'], 'statut' => $status],
                    );
                }
                $type = 'trajet_annule';
                $message =
                    'Le trajet ' .
                    $trip['sens'] .
                    ' du ' .
                    (new \DateTimeImmutable($trip['date_locale']))->format('d/m/Y') .
                    ' à ' .
                    substr($trip['heure_depart'], 0, 5) .
                    ' a été annulé après la ' .
                    $reason .
                    ' du compte du conducteur.';
            } else {
                $recipients = [(int) $trip['conducteur_id']];
                foreach (['active', 'invitee'] as $status) {
                    $this->orm->update(
                        'reservation',
                        ['statut' => 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
                        ['trajet_id' => $trip['id'], 'passager_id' => $userId, 'statut' => $status],
                    );
                }
                $type = 'reservation_annulee';
                $message =
                    'Un passager a quitté le trajet ' .
                    $trip['sens'] .
                    ' du ' .
                    (new \DateTimeImmutable($trip['date_locale']))->format('d/m/Y') .
                    ' à ' .
                    substr($trip['heure_depart'], 0, 5) .
                    ' après la ' .
                    $reason .
                    ' de son compte.';
            }
            $recipients = array_values(array_diff(array_unique($recipients), [$userId]));
            foreach ($recipients as $recipient) {
                $this->notifications->publish($recipient, $type, $message, sendEmail: true, rideId: (int) $trip['id']);
            }
        }
    }

    private function isActive(array $user): bool
    {
        return $user['email_verifie_le'] !== null && $user['approuve_le'] !== null && $user['suspendu_le'] === null;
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
