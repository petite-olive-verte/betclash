<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Session;
use App\Module\Core\Repository\SessionRepository;
use App\Module\Core\Security\SessionCookie;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Le « nouveau lien » du commissaire (MVP-19, doc/13-tickets.md §1).
 *
 * Le MVP a coupé le code de reprise à quatre chiffres de
 * doc/05-flow-invitation.md §5 : le commissaire, qui voit le joueur en face de
 * lui, lui montre un QR à scanner.
 *
 * Deux verrous, parce qu'un QR se photographie par-dessus une épaule :
 *
 * - une **signature avec expiration**, dix minutes, qui rend l'URL
 *   infalsifiable et périssable ;
 * - un **jeton à usage unique** en base, qui la rend non rejouable dans cette
 *   fenêtre. Demander un nouveau lien écrase le précédent.
 *
 * Reprendre sa place **révoque les sessions restées ouvertes** : une seule
 * session active par participant (doc/05-flow-invitation.md §5.1). La session
 * ainsi ouverte n'est pas staff — ce drapeau vit sur la session, et se regagne
 * par le mot de passe.
 */
final readonly class RecoveryLink
{
    /** Le temps qu'il faut pour sortir son téléphone et viser le QR. */
    private const string LIFETIME = '+10 minutes';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SessionRepository $sessions,
        private UriSigner $signer,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /** L'URL à montrer en QR. Elle périme la précédente. */
    public function issue(Participant $participant): string
    {
        $nonce = $participant->openRecovery();
        $this->entityManager->flush();

        return $this->signer->sign(
            $this->urls->generate('recovery', [
                'code' => $participant->getEvent()->getJoinCode()->value,
                'participant' => $participant->getId()->toRfc4122(),
                'nonce' => $nonce,
            ], UrlGeneratorInterface::ABSOLUTE_URL),
            new \DateTimeImmutable(self::LIFETIME),
        );
    }

    /**
     * Le joueur confirme : ses anciennes sessions tombent, une nouvelle
     * s'ouvre, et son jeton de reprise est brûlé. Rend le jeton du cookie, ou
     * `null` si le lien avait déjà servi.
     */
    public function claim(Participant $participant, string $nonce, ?string $userAgent): ?string
    {
        if (!$participant->consumeRecovery($nonce)) {
            return null;
        }

        return $this->reopen($participant, $userAgent);
    }

    /**
     * Rend sa place au participant sur ce téléphone : les autres sessions
     * sont révoquées, une neuve s'ouvre. C'est le geste commun au lien du
     * commissaire et au code à 4 chiffres (#192). La session ouverte n'est
     * pas staff.
     */
    public function reopen(Participant $participant, ?string $userAgent): string
    {
        $token = SessionCookie::newToken();

        $this->entityManager->wrapInTransaction(function () use ($participant, $token, $userAgent): void {
            foreach ($this->sessions->activeOf($participant) as $session) {
                $session->revoke();
            }

            $this->entityManager->persist(new Session(
                $participant,
                SessionCookie::hash($token),
                null === $userAgent ? null : \mb_substr($userAgent, 0, 120),
            ));
        });

        return $token;
    }
}
