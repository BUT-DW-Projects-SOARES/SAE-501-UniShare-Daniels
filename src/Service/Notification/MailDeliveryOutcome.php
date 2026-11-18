<?php

namespace App\Service\Notification;

enum MailDeliveryOutcome
{
    case Sent;
    case Retryable;
    case Rejected;
    case Uncertain;
    case Skipped;
}
