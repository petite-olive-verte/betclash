<?php

declare(strict_types=1);

namespace App\Module\Core\Twig;

use App\Module\Core\Repository\ParticipantRepository;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Les demandes pour jouer dans les gabarits du desk (#264) : la barre de chaque
 * section les signale, pour que le greffier les voie où qu'il soit. Une
 * fonction, comme `desk_guide`, pour qu'aucune section n'ait à y penser.
 */
final class PlayRequestExtension extends AbstractExtension
{
    public function __construct(private readonly ParticipantRepository $participants)
    {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('play_requests', $this->participants->playRequests(...)),
        ];
    }
}
