<?php

namespace App\Service\Admin;

/** Signale une erreur métier présentable à l’administrateur sans exposer les détails SQL. */
final class AdminOperationException extends \RuntimeException {}
