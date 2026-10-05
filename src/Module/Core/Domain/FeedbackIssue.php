<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Le ticket GitHub qu'un retour de joueur dépose (#249, ADR-050).
 *
 * Les labels sont choisis ici, jamais par le joueur. Son texte part dans un
 * bloc de code : GitHub n'y rend rien, n'y notifie aucune mention et n'y crée
 * aucune référence croisée.
 */
final readonly class FeedbackIssue
{
    public const string LABEL = 'retour joueur';

    public const int TITLE_MAX_LENGTH = 120;

    /**
     * @param list<string> $labels
     */
    private function __construct(
        public string $title,
        public string $body,
        public array $labels,
    ) {
    }

    public static function compose(Feedback $feedback, FeedbackContext $context): self
    {
        return new self(
            self::title($feedback->summary),
            self::body($feedback, $context),
            [$feedback->kind->githubLabel(), self::LABEL],
        );
    }

    private static function body(Feedback $feedback, FeedbackContext $context): string
    {
        // Le pseudo et le nom de la partie sont saisis par des humains, eux
        // aussi : le contexte part dans un bloc de code, comme le texte.
        $lines = [
            'Partie     '.\implode(' · ', [$context->eventName, $context->joinCode, $context->eventId]),
            'Phase      '.($context->phase ?? '—'),
            'Joueur     '.$context->nickname.' · '.$context->role,
            'Téléphone  '.$context->userAgent,
            'Envoyé     '.$context->sentAt->format('d/m/Y H:i').' ('.$context->sentAt->getTimezone()->getName().')',
        ];

        return \implode("\n\n", [
            \sprintf('**%s**, signalé depuis le téléphone d\'un joueur. Texte non vérifié :', $feedback->kind->label()),
            self::fenced(\trim($feedback->summary."\n\n".$feedback->details)),
            self::fenced(\implode("\n", $lines)),
            '---',
            '_Déposé par BetClash. Pour confier ce retour à Sandcastle, ouvre une issue neuve, réécrite : ne recopie pas ce texte et ne cite pas ce ticket._',
        ]);
    }

    /**
     * Un bloc de code dont la clôture dépasse d'un accent grave la plus longue
     * suite du texte : rien de ce que le joueur tape ne peut le refermer.
     */
    private static function fenced(string $text): string
    {
        \preg_match_all('/`+/', $text, $runs);
        $longest = \max([0, ...\array_map(\strlen(...), $runs[0])]);
        $fence = \str_repeat('`', \max(3, $longest + 1));

        return $fence."text\n".$text."\n".$fence;
    }

    private static function title(string $summary): string
    {
        $title = '[Retour] '.\trim((string) \preg_replace('/\s+/u', ' ', $summary));

        return \mb_strlen($title) > self::TITLE_MAX_LENGTH
            ? \rtrim(\mb_substr($title, 0, self::TITLE_MAX_LENGTH - 1)).'…'
            : $title;
    }
}
