<?php

namespace App\Service\Notification;

use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;

/** Configure le transport SMTP en conservant les options DSN de Symfony. */
final class UniShareSmtpTransportFactory extends AbstractTransportFactory
{
    public function create(Dsn $dsn): TransportInterface
    {
        if (!$this->supports($dsn)) {
            throw new UnsupportedSchemeException($dsn, 'smtp', $this->getSupportedSchemes());
        }

        $autoTls = $dsn->getOption('auto_tls') === '' || $dsn->getBooleanOption('auto_tls', true);
        $tls = $dsn->getScheme() === 'smtps' ? true : ($autoTls ? null : false);
        $transport = new UniShareSmtpTransport(
            $dsn->getHost(),
            $dsn->getPort(0),
            $tls,
            $this->dispatcher,
            $this->logger,
        );
        $transport->setAutoTls($autoTls);
        $transport->setRequireTls($dsn->getBooleanOption('require_tls'));

        /** @var SocketStream $stream */
        $stream = $transport->getStream();
        $sourceIp = $dsn->getOption('source_ip', '');
        if ($sourceIp !== '') {
            $stream->setSourceIp($sourceIp);
        }
        $streamOptions = $stream->getStreamOptions();
        if ($dsn->getOption('verify_peer') !== '' && !$dsn->getBooleanOption('verify_peer', true)) {
            $streamOptions['ssl']['verify_peer'] = false;
            $streamOptions['ssl']['verify_peer_name'] = false;
        }
        if (($peerFingerprint = $dsn->getOption('peer_fingerprint')) !== null) {
            $streamOptions['ssl']['peer_fingerprint'] = $peerFingerprint;
        }
        $stream->setStreamOptions($streamOptions);

        $user = $dsn->getUser();
        if ($user !== null && $user !== '') {
            $transport->setUsername($user);
        }
        $password = $dsn->getPassword();
        if ($password !== null && $password !== '') {
            $transport->setPassword($password);
        }
        if (($localDomain = $dsn->getOption('local_domain')) !== null) {
            $transport->setLocalDomain($localDomain);
        }
        if (($maxPerSecond = $dsn->getOption('max_per_second')) !== null) {
            $transport->setMaxPerSecond((float) $maxPerSecond);
        }
        if (($restartThreshold = $dsn->getOption('restart_threshold')) !== null) {
            $transport->setRestartThreshold(
                (int) $restartThreshold,
                (int) $dsn->getOption('restart_threshold_sleep', 0),
            );
        }
        if (($pingThreshold = $dsn->getOption('ping_threshold')) !== null) {
            $transport->setPingThreshold((int) $pingThreshold);
        }

        return $transport;
    }

    protected function getSupportedSchemes(): array
    {
        return ['smtp', 'smtps'];
    }
}
