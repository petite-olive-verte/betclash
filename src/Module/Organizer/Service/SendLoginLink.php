<?php

declare(strict_types=1);

namespace App\Module\Organizer\Service;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\StaffRole;
use App\Module\Core\Entity\StaffMember;
use App\Module\Core\Security\OrganizerProvider;
use App\Module\Organizer\Domain\EventDates;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\LoginLink\LoginLinkHandlerInterface;

/**
 * Envoie à une adresse son lien de connexion (#169).
 *
 * La réponse est la même, que l'adresse ait déjà un compte ou non : le compte
 * naît au premier lien suivi (`OnOrganizerLogin`), et l'écran ne doit pas
 * apprendre à un curieux qui est déjà inscrit.
 */
final readonly class SendLoginLink
{
    public function __construct(
        private OrganizerProvider $organizers,
        private LoginLinkHandlerInterface $links,
        private MailerInterface $mailer,
        #[Autowire(service: 'limiter.organizer_login_link')]
        private RateLimiterFactoryInterface $perAddress,
        #[Autowire(service: 'limiter.organizer_login_link_ip')]
        private RateLimiterFactoryInterface $perIp,
        #[Autowire('%env(MAILER_FROM)%')]
        private string $from,
        #[Autowire('%organizer.login_link_lifetime%')]
        private int $lifetime,
    ) {
    }

    /**
     * @return bool `false` si l'adresse ou le réseau a déjà trop demandé : rien n'est parti
     */
    public function send(EmailAddress $email, string $ip): bool
    {
        // Les deux limiteurs se consultent l'un après l'autre : une adresse
        // bloquée ne doit pas user le quota de tout le réseau.
        if (!$this->perAddress->create($email->value)->consume()->isAccepted()
            || !$this->perIp->create($ip)->consume()->isAccepted()) {
            return false;
        }

        $link = $this->links->createLoginLink($this->organizers->loadUserByIdentifier($email->value));

        $this->mailer->send(
            (new TemplatedEmail())
                ->from(Address::create($this->from))
                ->to($email->value)
                ->subject('Ton lien de connexion BetClash')
                ->htmlTemplate('email/login-link.html.twig')
                ->textTemplate('email/login-link.txt.twig')
                ->context(['url' => $link->getUrl(), 'minutes' => \intdiv($this->lifetime, 60), 'address' => $email->value]),
        );

        return true;
    }

    /**
     * L'invitation d'un membre de l'équipe (#174) : un lien de connexion
     * comme un autre, dans un e-mail qui dit qui invite, à quoi et pourquoi.
     * Le suivre accepte l'invitation (`OnOrganizerLogin`).
     *
     * @return bool `false` si l'adresse ou le réseau a déjà trop reçu : rien n'est parti
     */
    public function sendInvitation(StaffMember $member, string $ip): bool
    {
        $email = $member->getEmail();

        if (!$this->perAddress->create($email->value)->consume()->isAccepted()
            || !$this->perIp->create($ip)->consume()->isAccepted()) {
            return false;
        }

        $link = $this->links->createLoginLink($this->organizers->loadUserByIdentifier($email->value));
        $event = $member->getEvent();
        // Toujours « Tu es commissaire » : le greffier est sorti de l'interface
        // tant que ses droits ne sont pas séparés (#215). Le gabarit garde sa
        // variante pour quand il reviendra (#211).
        $role = StaffRole::Commissioner;

        $this->mailer->send(
            (new TemplatedEmail())
                ->from(Address::create($this->from))
                ->to($email->value)
                ->subject(\sprintf('%s te propose d\'être %s de « %s »', $member->getInvitedBy()?->getEmail()->value ?? 'L\'organisateur', \mb_strtolower($role->label()), $event->getName()))
                ->htmlTemplate('email/invitation.html.twig')
                ->textTemplate('email/invitation.txt.twig')
                ->context([
                    'url' => $link->getUrl(),
                    'minutes' => \intdiv($this->lifetime, 60),
                    'event' => $event->getName(),
                    'edition' => $event->getEdition(),
                    'dates' => EventDates::describe($event->getStartsAt(), $event->getEndsAt(), $event->getTimezone()),
                    'role' => $role->label(),
                    'role_key' => $role->value,
                    'duty' => $role->duty(),
                    'inviter' => $member->getInvitedBy()?->getEmail()->value,
                ]),
        );

        return true;
    }
}
