<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

use App\Module\Core\Domain\Exception\InvalidFeedback;

/**
 * Un retour de joueur (#249), tel qu'il l'a saisi dans « Dis-nous » : un bug ou
 * une idée, une phrase, et un détail s'il en a un.
 */
final readonly class Feedback
{
    public const int SUMMARY_MAX_LENGTH = 200;

    public const int DETAILS_MAX_LENGTH = 2000;

    private function __construct(
        public FeedbackKind $kind,
        public string $summary,
        public string $details,
    ) {
    }

    /**
     * @throws InvalidFeedback si la phrase manque, ou si le texte déborde
     */
    public static function fromForm(string $kind, string $summary, string $details): self
    {
        $summary = \trim($summary);
        $details = \trim($details);

        if ('' === $summary) {
            throw new InvalidFeedback('Dis-le en une phrase.');
        }

        if (\mb_strlen($summary) > self::SUMMARY_MAX_LENGTH || \mb_strlen($details) > self::DETAILS_MAX_LENGTH) {
            throw new InvalidFeedback('C\'est un peu long : garde l\'essentiel.');
        }

        return new self(FeedbackKind::tryFrom($kind) ?? FeedbackKind::Bug, $summary, $details);
    }
}
