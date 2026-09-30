<?php

declare(strict_types=1);

namespace App\Shared\Twig;

use Psr\Clock\ClockInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `ago(instant)` : « il y a 40 s », « 2 min », « 1 h » — l'âge d'une mise dans
 * le fil « Sur ce duel » (#162). `assets/controllers/ago_controller.js` le
 * fait vieillir ensuite sur le téléphone, au même format.
 */
final class AgoExtension extends AbstractExtension
{
    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('ago', $this->ago(...))];
    }

    public function ago(\DateTimeImmutable $instant): string
    {
        $seconds = \max(0, $this->clock->now()->getTimestamp() - $instant->getTimestamp());

        return match (true) {
            $seconds < 60 => \sprintf('il y a %d s', $seconds),
            $seconds < 3600 => \sprintf('%d min', \intdiv($seconds, 60)),
            default => \sprintf('%d h', \intdiv($seconds, 3600)),
        };
    }
}
