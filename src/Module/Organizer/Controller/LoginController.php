<?php

declare(strict_types=1);

namespace App\Module\Organizer\Controller;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\Exception\InvalidEmailAddress;
use App\Module\Core\Entity\User;
use App\Module\Organizer\Service\SendLoginLink;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * La porte de l'organisateur (#169) : une adresse, un lien par e-mail.
 *
 * Les deux écrans sont ceux de la maquette « Organisateur Web », section 1,
 * en clair : c'est une page publique.
 */
final class LoginController extends AbstractController
{
    /** L'adresse du dernier lien demandé, pour que l'écran suivant la rappelle. */
    private const string SENT_TO = 'organizer_login_sent_to';

    public function __construct(
        private readonly SendLoginLink $links,
        #[Autowire('%organizer.login_link_lifetime%')]
        private readonly int $lifetime,
    ) {
    }

    #[Route('/connexion', name: 'organizer_login', methods: ['GET', 'POST'])]
    public function login(Request $request, AuthenticationUtils $authentication): Response
    {
        if ($this->getUser() instanceof User) {
            return $this->redirectToRoute('organizer_events');
        }

        if (!$request->isMethod('POST')) {
            // Un lien périmé ou déjà servi revient ici, avec son échec.
            $failed = null !== $authentication->getLastAuthenticationError();

            return $this->form($failed ? 'Ce lien a expiré ou a déjà servi. Demandes-en un autre.' : null);
        }

        $payload = $request->getPayload();
        $raw = $payload->getString('email');

        if (!$this->isCsrfTokenValid('organizer_login', $payload->getString('_csrf_token'))) {
            return $this->form('Le formulaire a expiré. Recommence.', $raw);
        }

        try {
            $email = EmailAddress::fromString($raw);
        } catch (InvalidEmailAddress $refused) {
            return $this->form($refused->getMessage(), $raw);
        }

        if (!$this->links->send($email, $request->getClientIp() ?? '')) {
            return $this->form(
                'Trop de liens demandés d\'un coup. Attends un quart d\'heure, ou ouvre le dernier reçu.',
                $email->value,
                Response::HTTP_TOO_MANY_REQUESTS,
            );
        }

        $request->getSession()->set(self::SENT_TO, $email->value);

        return $this->redirectToRoute('organizer_login_sent');
    }

    #[Route('/connexion/envoye', name: 'organizer_login_sent', methods: ['GET'])]
    public function sent(Request $request): Response
    {
        $email = $request->getSession()->get(self::SENT_TO);

        if (!\is_string($email)) {
            return $this->redirectToRoute('organizer_login');
        }

        return $this->render('organizer/login-sent.html.twig', ['email' => $email]);
    }

    /** Le pare-feu intercepte cette route : on n'arrive jamais jusqu'ici. */
    #[Route('/connexion/verifier', name: 'organizer_login_check', methods: ['GET'])]
    public function check(): never
    {
        throw new \LogicException('Le pare-feu « organizer » traite le lien magique.');
    }

    /** Idem : c'est le pare-feu qui déconnecte. */
    #[Route('/deconnexion', name: 'organizer_logout', methods: ['GET', 'POST'])]
    public function logout(): never
    {
        throw new \LogicException('Le pare-feu « organizer » traite la déconnexion.');
    }

    private function form(?string $error = null, string $email = '', ?int $status = null): Response
    {
        return $this->render(
            'organizer/login.html.twig',
            ['error' => $error, 'email' => $email, 'minutes' => \intdiv($this->lifetime, 60)],
            new Response(status: $status ?? (null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY)),
        );
    }
}
