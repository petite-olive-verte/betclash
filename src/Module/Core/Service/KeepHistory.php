<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * « Garder mon historique » (#194, ADR-046) : le joueur donne une adresse, un
 * lien signé part par e-mail, et le lien confirmé rattache sa partie à un
 * compte. La même adresse sur deux éditions, c'est le même compte.
 *
 * Le compte ne donne aucun droit dans la partie. Il garde l'historique ; le
 * montrer viendra plus tard.
 */
final readonly class KeepHistory
{
    /** Le temps de relever sa boîte, pas plus. */
    private const string LIFETIME = '+1 day';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserRepository $users,
        private UriSigner $signer,
        private UrlGeneratorInterface $urls,
        private MailerInterface $mailer,
        #[Autowire(service: 'limiter.historique')]
        private RateLimiterFactoryInterface $limiter,
        #[Autowire('%env(MAILER_FROM)%')]
        private string $from,
    ) {
    }

    /**
     * Envoie le lien de rattachement. Faux quand l'adresse a déjà reçu trop de
     * liens ce quart d'heure.
     */
    public function request(Participant $participant, EmailAddress $email): bool
    {
        if (!$this->limiter->create($email->value)->consume()->isAccepted()) {
            return false;
        }

        $event = $participant->getEvent();
        $link = $this->signer->sign(
            $this->urls->generate('player_history_confirm', [
                'code' => $event->getJoinCode()->value,
                'participant' => $participant->getId()->toRfc4122(),
                'email' => $email->value,
            ], UrlGeneratorInterface::ABSOLUTE_URL),
            new \DateTimeImmutable(self::LIFETIME),
        );

        $this->mailer->send(
            (new TemplatedEmail())
                ->from(Address::create($this->from))
                ->to($email->value)
                ->subject(\sprintf('Garder ta partie de %s', $event->getName()))
                ->htmlTemplate('email/history-link.html.twig')
                ->textTemplate('email/history-link.txt.twig')
                ->context(['url' => $link, 'nickname' => $participant->getNickname(), 'event' => $event->getName(), 'edition' => $event->getEdition()]),
        );

        return true;
    }

    /** Le lien confirmé : la partie se rattache au compte de cette adresse, créé au besoin. */
    public function confirm(Participant $participant, EmailAddress $email): User
    {
        $account = $this->users->findOneByEmail($email);

        if (!$account instanceof User) {
            $account = new User($email);
            $this->entityManager->persist($account);
        }

        $participant->keepWith($account);
        $this->entityManager->flush();

        return $account;
    }
}
