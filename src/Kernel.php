<?php

declare(strict_types=1);

namespace App;

use App\Shared\DependencyInjection\BetclashExtension;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * Le MVP n'a pas de bundle applicatif : l'extension qui lit
     * `config/betclash.yaml` est enregistrée à la main (doc/13-tickets.md §2).
     */
    protected function build(ContainerBuilder $container): void
    {
        $container->registerExtension(new BetclashExtension());
    }
}
