<?php

namespace App\Tests\Unit\Notification;

use App\Command\PushKeysCommand;
use Minishlink\WebPush\VAPID;
use App\Service\Notification\PushConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class PushKeysTest extends TestCase
{
    public function testKeysAreCreatedOnceAndCorruptionNeverRotatesThem(): void
    {
        $directory = sys_get_temp_dir() . '/unishare-push-keys-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $file = $directory . '/var/push/vapid.json';
        try {
            $command = new CommandTester(new PushKeysCommand($directory));
            self::assertSame(0, $command->execute([]));
            $original = file_get_contents($file);
            self::assertSame(0, $command->execute([]));
            self::assertSame($original, file_get_contents($file));
            $configuration = new PushConfiguration(
                $directory,
                'mailto:test@example.invalid',
                'https://example.invalid',
            );
            self::assertNotSame('', $configuration->publicKey());
            $keys = json_decode($original, true);
            $other = VAPID::createVapidKeys();
            $encode = static fn(string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
            foreach (
                [
                    ['publicKey' => 'invalid', 'privateKey' => 'invalid'],
                    ['publicKey' => $encode("\x04" . str_repeat("\0", 64)), 'privateKey' => $keys['privateKey']],
                    ['publicKey' => $other['publicKey'], 'privateKey' => $keys['privateKey']],
                    ['publicKey' => $keys['publicKey'], 'privateKey' => $other['privateKey']],
                    ['publicKey' => $keys['publicKey'], 'privateKey' => $encode(str_repeat("\0", 32))],
                ]
                as $corrupt
            ) {
                $contents = json_encode($corrupt);
                file_put_contents($file, $contents);
                self::assertSame(1, $command->execute([]));
                self::assertSame($contents, file_get_contents($file));
                self::assertSame('', $configuration->publicKey());
                self::assertFalse(PushConfiguration::validKeyPair($corrupt));
            }
        } finally {
            foreach ([$file, $directory . '/var/push/install.lock'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($directory . '/var/push');
            rmdir($directory . '/var');
            rmdir($directory);
        }
    }
}
