<?php

namespace App\Service\Notification;

use Symfony\Component\Mailer\Exception\TransportException;

/** Avant le marqueur de fin de DATA, un échec temporaire permet de réessayer sans doubler la livraison. */
final class SmtpBeforeDataEndException extends TransportException {}
