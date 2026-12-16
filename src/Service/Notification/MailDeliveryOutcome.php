<?php

namespace App\Service\Notification;

enum MailDeliveryOutcome
{
    case Sent;
    case Retryable;
    case Rejected;
    // Le serveur a peut-être accepté le courriel. Une relance automatique risquerait de le livrer deux fois.
    case Uncertain;
    case Skipped;
}
