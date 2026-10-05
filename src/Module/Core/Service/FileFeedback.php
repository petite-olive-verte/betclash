<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\Exception\FeedbackNotFiled;
use App\Module\Core\Domain\Feedback;
use App\Module\Core\Domain\FeedbackContext;
use App\Module\Core\Domain\FeedbackIssue;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Dépose un retour de joueur en ticket dans le dépôt GitHub du projet (#249,
 * ADR-050).
 *
 * L'appel part pendant la requête du joueur : Messenger n'a pas de worker. Un
 * seul envoi à la fois pour toute l'application, et une durée totale bornée
 * par le client (`config/packages/http_client.yaml`) : un GitHub lent ne
 * retient jamais qu'un thread de la salle.
 */
final readonly class FileFeedback
{
    public function __construct(
        #[Autowire(service: 'github.client')]
        private HttpClientInterface $github,
        #[Autowire('%env(BETCLASH_FEEDBACK_GITHUB_TOKEN)%')]
        private string $token,
        #[Autowire('%env(BETCLASH_FEEDBACK_GITHUB_REPOSITORY)%')]
        private string $repository,
        #[Autowire('%kernel.project_dir%/var/feedback.lock')]
        private string $lockPath,
        private LoggerInterface $logger,
    ) {
    }

    /** Sans jeton, la fonction est éteinte : aucune entrée ne s'affiche. */
    public function isEnabled(): bool
    {
        return '' !== $this->token;
    }

    /**
     * @return int|null le numéro du ticket, ou `null` si GitHub n'a pas répondu à temps
     *
     * @throws FeedbackNotFiled si le retour n'est pas parti, et qu'on le sait
     */
    public function __invoke(Feedback $feedback, FeedbackContext $context): ?int
    {
        $lock = \fopen($this->lockPath, 'c');

        if (false === $lock) {
            $this->logger->error('Le verrou des retours ne s\'ouvre pas : {path}', ['path' => $this->lockPath]);

            throw new FeedbackNotFiled('Ton message n\'est pas parti. Réessaie dans un moment.');
        }

        if (!\flock($lock, \LOCK_EX | \LOCK_NB)) {
            \fclose($lock);

            throw new FeedbackNotFiled('Un autre message part en ce moment. Réessaie dans quelques secondes.');
        }

        try {
            return $this->file(FeedbackIssue::compose($feedback, $context));
        } finally {
            \flock($lock, \LOCK_UN);
            \fclose($lock);
        }
    }

    private function file(FeedbackIssue $issue): ?int
    {
        try {
            $response = $this->github->request('POST', \sprintf('/repos/%s/issues', $this->repository), [
                'auth_bearer' => $this->token,
                'json' => ['title' => $issue->title, 'body' => $issue->body, 'labels' => $issue->labels],
            ]);
            $status = $response->getStatusCode();
        } catch (TransportExceptionInterface $failure) {
            if (!self::timedOut($failure)) {
                // DNS, connexion refusée : la requête n'a pas atteint GitHub.
                $this->logger->warning('Un retour de joueur n\'a pas joint GitHub : {reason}', ['reason' => $failure->getMessage()]);

                throw new FeedbackNotFiled('Ton message n\'est pas parti. Réessaie dans un moment.');
            }

            // Le ticket est peut-être créé : on ne fait pas renvoyer, mais le
            // texte reste dans le journal, pour ne rien perdre.
            $this->logger->error("Un retour de joueur est resté sans réponse de GitHub ({reason}). Le ticket est peut-être créé : {title}\n{body}", [
                'reason' => $failure->getMessage(),
                'title' => $issue->title,
                'body' => $issue->body,
            ]);

            return null;
        }

        if (201 !== $status) {
            $this->logger->warning('GitHub a refusé un retour de joueur ({status}).', ['status' => $status, 'title' => $issue->title]);

            throw new FeedbackNotFiled('Ton message n\'est pas parti. Réessaie dans un moment.');
        }

        // Le ticket existe : une réponse illisible ne doit pas le faire renvoyer.
        try {
            $number = $response->toArray(false)['number'] ?? null;
        } catch (ExceptionInterface) {
            return null;
        }

        return \is_int($number) ? $number : null;
    }

    /**
     * La requête est partie et GitHub n'a pas répondu à temps : le délai
     * d'inactivité, ou la durée totale que pose `max_duration`.
     *
     * Chaque client le dit à sa façon. `CurlHttpClient`, celui de la
     * production, lève une simple `TransportException` (« Operation timed
     * out ») ; le client natif écrit « Max duration was reached ». Une
     * connexion ou une résolution qui expire, elle, n'a pas atteint GitHub.
     */
    private static function timedOut(TransportExceptionInterface $failure): bool
    {
        return $failure instanceof TimeoutExceptionInterface
            || \str_contains($failure->getMessage(), 'Operation timed out')
            || \str_contains($failure->getMessage(), 'Max duration was reached');
    }
}
