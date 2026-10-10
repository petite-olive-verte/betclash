<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\Exception\InvalidPlayRequest;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\PlayRequestAnswered;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le retardataire qui veut jouer, et la réponse du greffier (#264,
 * doc/05-flow-invitation.md §4).
 *
 * Trois gestes. Le spectateur **demande**, depuis l'entrée ou son téléphone.
 * Le desk **fait jouer** — qu'il y ait eu demande ou non, le commissaire
 * voyant la personne en face de lui — ou **refuse**.
 *
 * Faire jouer ne touche qu'au rôle : le nouveau joueur entre dans le cercle du
 * prochain tour généré (doc/08-appariement-suisse.md §6), il part de zéro
 * point, et ses jetons restent les siens. Un tour déjà publié ne bouge pas.
 */
final readonly class PlayRequest
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    /** @throws InvalidPlayRequest */
    public function ask(Participant $participant): void
    {
        $this->refuseUnlessAdmissible($participant);

        $participant->askToPlay();
        $this->entityManager->flush();
    }

    /** @throws InvalidPlayRequest */
    public function admit(Participant $participant): void
    {
        $this->refuseUnlessAdmissible($participant);

        $participant->admitToPlay();
        $this->entityManager->flush();

        $this->answer($participant, true);
    }

    /** @throws InvalidPlayRequest */
    public function decline(Participant $participant): void
    {
        if (!$participant->wantsToPlay()) {
            throw new InvalidPlayRequest(\sprintf('%s n\'a pas de demande en attente.', $participant->getNickname()));
        }

        $participant->declineToPlay();
        $this->entityManager->flush();

        $this->answer($participant, false);
    }

    /** Un spectateur encore là, dans une partie qui accueille. */
    private function refuseUnlessAdmissible(Participant $participant): void
    {
        if (!$participant->canBeAdmitted()) {
            throw new InvalidPlayRequest(\sprintf('%s ne peut pas entrer dans l\'appariement : seul un spectateur encore dans la partie le peut.', $participant->getNickname()));
        }

        if (!$participant->getEvent()->welcomesPlayers()) {
            throw new InvalidPlayRequest('Cette partie n\'accueille plus de joueurs.');
        }
    }

    private function answer(Participant $participant, bool $admitted): void
    {
        $this->bus->dispatch(new PlayRequestAnswered(
            $participant->getEvent()->getId(),
            $participant->getId(),
            $admitted,
        ));
    }
}
