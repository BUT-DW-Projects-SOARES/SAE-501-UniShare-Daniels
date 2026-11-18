<?php

namespace App\Service\Notification;

use Symfony\Component\Mailer\Exception\TransportException;

final class SmtpBeforeDataEndException extends TransportException {}
