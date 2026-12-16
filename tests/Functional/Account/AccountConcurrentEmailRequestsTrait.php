<?php

namespace App\Tests\Functional\Account;

use Symfony\Component\Mime\Email;

trait AccountConcurrentEmailRequestsTrait
{
    public function testEmailDeliveryCannotOverwriteAConcurrentRequestOrResurrectAConsumedLink(): void
    {
        self::createClient();
        foreach (['replace', 'consume'] as $action) {
            foreach ([false, true] as $failure) {
                $user = $this->account();
                $token = '';
                $working = $this->emailProfile(function (Email $mail) use (&$token): void {
                    preg_match('~/compte/confirmer-email/([a-f0-9]{64})~', $mail->getTextBody(), $match);
                    $token = $match[1];
                });
                $working->requestEmail($user->getId(), 'profil-secret-12345', 'initial@example.invalid');
                $oldToken = $token;
                $concurrent = $this->emailProfile(function () use (
                    $user,
                    $working,
                    $oldToken,
                    $action,
                    $failure,
                ): void {
                    if ($action === 'replace') {
                        $working->requestEmail($user->getId(), 'profil-secret-12345', 'latest@example.invalid');
                    } else {
                        self::assertTrue($working->confirmEmail($user->getId(), $oldToken));
                    }
                    if ($failure) {
                        throw new \RuntimeException('Delivery failure after concurrent action');
                    }
                });
                try {
                    $concurrent->requestEmail($user->getId(), 'profil-secret-12345', 'stale@example.invalid');
                    self::fail('An obsolete or failed delivery must be rejected.');
                } catch (\DomainException $error) {
                    self::assertStringContainsString(
                        $failure ? 'n’a pas pu être confirmé' : 'a changé',
                        $error->getMessage(),
                    );
                }
                self::assertFalse($working->confirmEmail($user->getId(), $oldToken));
                if ($action === 'replace') {
                    self::assertTrue($working->confirmEmail($user->getId(), $token));
                } else {
                    self::assertFalse(
                        $this->database->fetchOne(
                            'SELECT utilisateur_id FROM changement_email WHERE utilisateur_id = ?',
                            [$user->getId()],
                        ),
                    );
                }
                // Chaque scénario libère l'adresse pour le suivant.
                $this->database->delete('utilisateur', ['id' => $user->getId()]);
            }
        }
    }

    public function testIndependentEmailRequestsSerializeTheirFinalSnapshotValidation(): void
    {
        self::createClient();
        $user = $this->account();
        $directory = sys_get_temp_dir() . '/unishare-email-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        $processes = [];
        $wait = static function (string $stage) use ($directory, &$processes): void {
            $deadline = microtime(true) + 10;
            while (!is_file($directory . '/' . $stage)) {
                foreach ($processes as $process) {
                    $process->checkTimeout();
                    if (!$process->isRunning()) {
                        self::fail('Worker stopped before ' . $stage . ': ' . $process->getErrorOutput());
                    }
                }
                if (microtime(true) >= $deadline) {
                    self::fail('Timed out waiting for worker stage: ' . $stage);
                }
                usleep(10000);
            }
        };
        try {
            foreach (['first', 'second'] as $name) {
                $process = new \Symfony\Component\Process\Process(
                    [
                        PHP_BINARY,
                        __DIR__ . '/EmailRequestWorker.php',
                        $directory,
                        $name,
                        (string) $user->getId(),
                        $name . '-' . bin2hex(random_bytes(8)) . '@example.invalid',
                    ],
                    dirname(__DIR__, 3),
                    ['APP_ENV' => 'test', 'APP_DEBUG' => '0', 'MAILER_DSN' => 'null://null'],
                    null,
                    20,
                );
                $processes[$name] = $process;
                $process->start();
            }
            $wait('first.smtp');
            $wait('second.smtp');
            self::assertNotSame(
                file_get_contents($directory . '/first.connection'),
                file_get_contents($directory . '/second.connection'),
            );
            touch($directory . '/release-first-smtp');
            $wait('first.read');
            touch($directory . '/release-second-smtp');
            $wait('second.enter');
            // Le premier garde le snapshot verrouillé pendant que le second tente sa validation finale.
            $until = microtime(true) + 0.3;
            while (microtime(true) < $until) {
                self::assertFileDoesNotExist(
                    $directory . '/second.read',
                    'The second snapshot read must wait for the first transaction.',
                );
                $processes['second']->checkTimeout();
                self::assertTrue($processes['second']->isRunning(), $processes['second']->getErrorOutput());
                usleep(10000);
            }
            touch($directory . '/release-first');
            foreach ($processes as $process) {
                $process->wait();
                self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
            }
            self::assertSame('success', file_get_contents($directory . '/first.result'));
            self::assertSame(
                'Le compte ou la demande a changé. Réessayez.',
                file_get_contents($directory . '/second.result'),
            );
            $profile = $this->emailProfile(static function (): void {
                self::fail('Confirmation must not send mail.');
            });
            self::assertFalse($profile->confirmEmail($user->getId(), file_get_contents($directory . '/second.smtp')));
            self::assertTrue($profile->confirmEmail($user->getId(), file_get_contents($directory . '/first.smtp')));
            self::assertFalse($profile->confirmEmail($user->getId(), file_get_contents($directory . '/first.smtp')));
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
            foreach (glob($directory . '/*') as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }
}
