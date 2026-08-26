<?php

declare(strict_types=1);

namespace App\Shared\Realtime;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Twig\Environment;

/**
 * Le seul chemin par lequel un module pousse quelque chose : un fragment Twig
 * rendu **une fois** côté serveur, reçu tel quel par tous les abonnés du canal
 * (doc/07-temps-reel.md §3). Jamais d'état à recalculer côté client.
 *
 * Le caractère privé n'est pas un argument qu'on peut oublier : il se déduit du
 * canal, donc le solde d'un joueur ne peut pas partir en clair par distraction.
 */
final readonly class Publish
{
    public function __construct(
        private HubInterface $hub,
        private Environment $twig,
    ) {
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function stream(string $topic, string $template, array $parameters = []): void
    {
        $this->hub->publish(new Update(
            $topic,
            $this->twig->render($template, $parameters),
            Topic::isPrivate($topic),
        ));
    }
}
