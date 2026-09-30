<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Core\Domain\Exception\InvalidJoinCode;
use App\Module\Core\Domain\Exception\InvalidNickname;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Ce que les commandes de secours partagent : retrouver la partie derrière un
 * code, et un participant derrière un pseudo (MVP-26, #27).
 *
 * Elles passent par le dépôt et **non** par `EventFinder` : celui-ci est la
 * porte des joueurs, et il refuse une partie finie ou archivée. Une commande
 * de secours sert précisément quand le week-end est terminé.
 *
 * L'argument est un code de partie, **ou un slug** en repli (#147). La relance
 * prend le code de l'ancienne partie, pour que téléphones et mur gardent leur
 * adresse : ce code ne désigne alors plus l'archive, et son slug est la seule
 * poignée qui reste. Sans ce repli, le livre de comptes d'une répétition
 * deviendrait inexportable, contre ce que promet doc/03-flow-partie.md §9.
 */
trait FindsTheEvent
{
    private EventRepository $eventRepository;

    private ParticipantRepository $participantRepository;

    #[Required]
    public function setEventLookup(EventRepository $events, ParticipantRepository $participants): void
    {
        $this->eventRepository = $events;
        $this->participantRepository = $participants;
    }

    private function event(InputInterface $input, SymfonyStyle $io): ?Event
    {
        $code = self::text($input->getArgument('code'));

        try {
            $event = $this->eventRepository->findOneByJoinCode(JoinCode::fromString($code));
        } catch (InvalidJoinCode) {
            $event = null;
        }

        // Un argument qui n'est pas un code lisible, ou un code qui ne désigne
        // plus rien, est essayé comme slug avant qu'on abandonne.
        $event ??= $this->eventRepository->findOneBySlug($code);

        if (!$event instanceof Event) {
            $io->error(\sprintf('Aucune partie sous le code ni le slug « %s ».', $code));

            return null;
        }

        return $event;
    }

    private function participant(Event $event, string $nickname, SymfonyStyle $io): ?Participant
    {
        try {
            $key = Nickname::fromString($nickname)->key;
        } catch (InvalidNickname) {
            $key = null;
        }

        $participant = null === $key
            ? null
            : $this->participantRepository->findOneBy(['event' => $event, 'nicknameKey' => $key]);

        if (!$participant instanceof Participant) {
            $io->error(\sprintf('« %s » n\'est pas dans la partie.', $nickname));

            return null;
        }

        return $participant;
    }

    /**
     * Le motif, refusé vide **avant** que quoi que ce soit ne s'écrive.
     *
     * La garde vit aussi dans les entités, et c'est là qu'elle fait foi ; ici
     * elle arrive plus tôt, parce que les services annulent et sanctionnent
     * dans une transaction, et qu'une exception qui en remonte ferme
     * l'EntityManager — le commissaire se retrouverait avec une console morte
     * et un doute sur ce qui a été écrit.
     */
    private function reason(InputInterface $input, SymfonyStyle $io, string $what): ?string
    {
        $reason = self::text($input->getOption('motif'));

        if ('' === $reason) {
            $io->error(\sprintf('%s sans motif ne se justifie pas : dis pourquoi avec --motif.', $what));

            return null;
        }

        return $reason;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? \trim((string) $value) : '';
    }
}
