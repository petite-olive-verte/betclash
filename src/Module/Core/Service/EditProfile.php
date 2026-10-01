<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\Avatar;
use App\Module\Core\Domain\Exception\InvalidNickname;
use App\Module\Core\Domain\Exception\NicknameAlreadyTaken;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Changer de pseudo et d'avatar depuis ses paramètres (#188), aux règles de
 * l'entrée : un pseudo valide, libre dans la partie, et un avatar du jeu.
 */
final readonly class EditProfile
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ParticipantRepository $participants,
    ) {
    }

    /**
     * @throws InvalidNickname      si le pseudo ne passe pas les règles de l'entrée
     * @throws NicknameAlreadyTaken si un autre joue déjà sous ce pseudo
     */
    public function __invoke(Participant $participant, string $rawNickname, string $avatar): void
    {
        $nickname = Nickname::fromString($rawNickname);

        if (!Avatar::exists($avatar)) {
            throw new InvalidNickname('Choisis un avatar.');
        }

        $holder = $this->participants->findOneByNickname($participant->getEvent(), $nickname);

        if ($holder instanceof Participant && !$holder->getId()->equals($participant->getId())) {
            throw new NicknameAlreadyTaken(\sprintf('« %s » est déjà dans la partie.', $nickname->value));
        }

        $participant->editProfile($nickname, $avatar);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $collision) {
            // Deux téléphones ont pris le même pseudo à la même seconde.
            throw new NicknameAlreadyTaken(\sprintf('« %s » est déjà dans la partie.', $nickname->value), previous: $collision);
        }
    }
}
