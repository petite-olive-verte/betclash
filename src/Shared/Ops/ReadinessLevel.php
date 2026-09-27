<?php

declare(strict_types=1);

namespace App\Shared\Ops;

/**
 * La gravité d'un constat de mise en production : une erreur empêche l'image de
 * servir, un avertissement s'affiche et laisse démarrer.
 */
enum ReadinessLevel: string
{
    case Error = 'error';
    case Warning = 'warning';
}
