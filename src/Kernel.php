<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

/** Sépare les caches des environnements de développement, de test et de production. */
final class Kernel extends BaseKernel
{
    use MicroKernelTrait;
}
