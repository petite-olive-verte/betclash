<?php

declare(strict_types=1);

namespace App\Module\Teams\Realtime;

use App\Module\Teams\Event\TeamsComposed;
use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Le téléphone d'un joueur placé, sorti, réparti ou dont l'équipe change de
 * nom (#295) se recharge : « Tu n'es dans aucune équipe » sur la page du
 * slogan, ou l'ancien nom en tête, ne doivent pas attendre un geste du
 * joueur.
 *
 * Un `refresh` sur son seul canal privé : les autres téléphones, qui écoutent
 * le canal `state` du mur, ne le reçoivent pas, et un joueur en train d'écrire
 * le slogan d'une équipe qui ne bouge pas garde sa saisie.
 */
final readonly class PlayerTeamPublisher
{
    public function __construct(private Publish $publish)
    {
    }

    #[AsMessageHandler]
    public function onTeamsComposed(TeamsComposed $composed): void
    {
        foreach ($composed->moved as $participantId) {
            $this->publish->stream(Topic::participant($composed->eventId, Uuid::fromString($participantId)), 'realtime/_refresh.html.twig');
        }
    }
}
