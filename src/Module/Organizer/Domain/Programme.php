<?php

declare(strict_types=1);

namespace App\Module\Organizer\Domain;

use App\Module\Core\Domain\EventMode;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Organizer\Domain\Exception\InvalidSetup;

/**
 * Le programme d'une partie, tel que l'étape 2 de l'assistant l'empile
 * (#172) : des phases dans l'ordre, et la cérémonie **toujours en dernier**,
 * seule de son espèce. Chaque geste rend un nouveau programme.
 */
final readonly class Programme
{
    /** Ce qu'on peut ajouter : la cérémonie est déjà là, et le temps libre n'a pas d'écran. */
    public const array ADDABLE = [PhaseKind::Slogans, PhaseKind::Duels, PhaseKind::TeamMatches, PhaseKind::Vote, PhaseKind::SloganVote];

    /** Les phases que les Jeux de Noël Lyve n'ont pas (#298). */
    private const array NOT_AT_CHRISTMAS = [PhaseKind::Duels, PhaseKind::Vote];

    /**
     * Les phases qu'on peut ajouter au programme d'une partie de ce mode.
     *
     * @return list<PhaseKind>
     */
    public static function addableIn(EventMode $mode): array
    {
        return $mode->isChristmas()
            ? \array_values(\array_filter(self::ADDABLE, static fn (PhaseKind $kind): bool => !\in_array($kind, self::NOT_AT_CHRISTMAS, true)))
            : self::ADDABLE;
    }

    /**
     * @throws InvalidSetup si le programme compte une phase que ce mode n'a pas
     */
    public function refuseUnlessFitFor(EventMode $mode): void
    {
        foreach ($this->phases as $phase) {
            if (!$mode->isChristmas() || !\in_array($phase->kind, self::NOT_AT_CHRISTMAS, true)) {
                continue;
            }

            throw new InvalidSetup(\sprintf('« %s » ne se joue pas aux Jeux de Noël Lyve.', PhasePlan::labelFor($phase->kind)));
        }
    }

    /**
     * @param list<PhasePlan> $phases
     *
     * @throws InvalidSetup si la cérémonie manque, n'est pas dernière, ou reste seule ; si le vote du slogan n'a pas de phase Slogans avant lui, ou se double
     */
    public function __construct(public array $phases)
    {
        $ceremonies = \array_keys(\array_filter($phases, static fn (PhasePlan $phase): bool => PhaseKind::Ceremony === $phase->kind));

        if ([\count($phases) - 1] !== $ceremonies) {
            throw new InvalidSetup('Le programme se termine par la cérémonie, et n\'en compte qu\'une.');
        }

        if (\count($phases) < 2) {
            throw new InvalidSetup('Le programme compte au moins une phase avant la cérémonie.');
        }

        // Le vote du slogan porte sur les slogans écrits avant lui (#280) :
        // une phase Slogans le précède, et il n'y en a qu'un.
        $kinds = \array_map(static fn (PhasePlan $phase): PhaseKind => $phase->kind, $phases);
        $vote = \array_search(PhaseKind::SloganVote, $kinds, true);

        if (\count(\array_filter($kinds, static fn (PhaseKind $kind): bool => PhaseKind::SloganVote === $kind)) > 1) {
            throw new InvalidSetup('Le programme ne compte qu\'un vote du slogan.');
        }

        if (\is_int($vote) && !\in_array(PhaseKind::Slogans, \array_slice($kinds, 0, $vote), true)) {
            throw new InvalidSetup('Le vote du slogan vient après la phase Slogans : ajoute-la d\'abord, ou place-la avant.');
        }
    }

    /**
     * Le programme de l'Olympiade, calé sur les dates d'un évènement neuf :
     * les duels à l'ouverture, les équipes le lendemain matin — le draft,
     * puis leurs matchs —, puis le vote et la remise des prix avant la fin.
     */
    public static function byDefault(\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): self
    {
        $secondMorning = $startsAt->modify('+1 day')->setTime(10, 0);

        return new self([
            new PhasePlan(PhaseKind::Duels, PhasePlan::labelFor(PhaseKind::Duels), $startsAt),
            new PhasePlan(PhaseKind::TeamMatches, PhasePlan::labelFor(PhaseKind::TeamMatches), $secondMorning < $endsAt ? $secondMorning : null),
            new PhasePlan(PhaseKind::Vote, PhasePlan::labelFor(PhaseKind::Vote), $endsAt->modify('-2 hours')),
            new PhasePlan(PhaseKind::Ceremony, PhasePlan::labelFor(PhaseKind::Ceremony), $endsAt->modify('-1 hour')),
        ]);
    }

    /**
     * Le programme des Jeux de Noël Lyve (#298), calé sur les dates de la
     * soirée : les slogans à l'arrivée, les matchs une demi-heure plus tard,
     * le vote du slogan une heure avant la fin et la remise des prix une
     * demi-heure avant.
     */
    public static function christmas(\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): self
    {
        $matches = $startsAt->modify('+30 minutes');

        return new self([
            new PhasePlan(PhaseKind::Slogans, PhasePlan::labelFor(PhaseKind::Slogans), $startsAt),
            new PhasePlan(PhaseKind::TeamMatches, PhasePlan::labelFor(PhaseKind::TeamMatches), $matches < $endsAt ? $matches : null),
            new PhasePlan(PhaseKind::SloganVote, PhasePlan::labelFor(PhaseKind::SloganVote), $endsAt->modify('-1 hour')),
            new PhasePlan(PhaseKind::Ceremony, 'Cérémonie', $endsAt->modify('-30 minutes')),
        ]);
    }

    /**
     * Le même programme, avec les libellés et les heures que le formulaire
     * de l'étape 2 renvoie, ligne par ligne. Le type d'une phase ne se prend
     * pas au formulaire : il ne change qu'en la retirant.
     *
     * @param array<array-key, mixed> $rows `phases[i][label]`, `phases[i][starts_at]`
     *
     * @throws InvalidSetup si une heure ne se lit pas ou si un libellé est vide
     */
    public function withEdits(array $rows, string $timezone): self
    {
        $plans = [];

        foreach ($this->phases as $index => $plan) {
            $row = \is_array($rows[$index] ?? null) ? $rows[$index] : [];
            $label = \is_string($row['label'] ?? null) ? $row['label'] : $plan->label;
            $startsAt = \is_string($row['starts_at'] ?? null) ? self::moment($row['starts_at'], $timezone) : $plan->startsAt;
            $plans[] = new PhasePlan($plan->kind, $label, $startsAt);
        }

        return new self($plans);
    }

    /**
     * Le geste d'un des boutons de l'étape 2 : `add` avec le type choisi,
     * `remove:i`, `up:i`, `down:i`, ou `move:i:j` quand la phase est glissée
     * à sa place. Sans geste, le programme ne bouge pas.
     */
    public function apply(string $gesture, string $kind): self
    {
        if ('add' === $gesture) {
            return $this->add(PhaseKind::tryFrom($kind) ?? throw new InvalidSetup('Choisis la phase à ajouter.'));
        }

        if (1 === \preg_match('/^move:(\d+):(\d+)$/', $gesture, $match)) {
            return $this->move((int) $match[1], (int) $match[2]);
        }

        if (1 !== \preg_match('/^(remove|up|down):(\d+)$/', $gesture, $match)) {
            return $this;
        }

        return match ($match[1]) {
            'remove' => $this->remove((int) $match[2]),
            'up' => $this->moveUp((int) $match[2]),
            default => $this->moveDown((int) $match[2]),
        };
    }

    /** Une phase de plus, juste avant la cérémonie. */
    public function add(PhaseKind $kind, ?\DateTimeImmutable $startsAt = null): self
    {
        if (!\in_array($kind, self::ADDABLE, true)) {
            throw new InvalidSetup('Cette phase ne s\'ajoute pas au programme.');
        }

        $phases = $this->phases;
        \array_splice($phases, \count($phases) - 1, 0, [new PhasePlan($kind, PhasePlan::labelFor($kind), $startsAt)]);

        return new self($phases);
    }

    /** Le programme sans aucune phase de ce type. La cérémonie ne s'en va pas ainsi. */
    public function without(PhaseKind $kind): self
    {
        if (PhaseKind::Ceremony === $kind) {
            throw new InvalidSetup('La cérémonie reste en dernier : elle ne se retire pas.');
        }

        return new self(\array_values(\array_filter($this->phases, static fn (PhasePlan $phase): bool => $kind !== $phase->kind)));
    }

    public function remove(int $index): self
    {
        $this->refuseTheCeremony($index);

        $phases = $this->phases;
        \array_splice($phases, $index, 1);

        return new self($phases);
    }

    /** La phase passe avant celle qui la précède. La première ne bouge pas. */
    public function moveUp(int $index): self
    {
        $this->refuseTheCeremony($index);

        return 0 === $index ? $this : $this->swap($index - 1, $index);
    }

    /** La phase passe après celle qui la suit, sans jamais passer la cérémonie. */
    public function moveDown(int $index): self
    {
        $this->refuseTheCeremony($index);

        return $index + 1 >= \count($this->phases) - 1 ? $this : $this->swap($index, $index + 1);
    }

    /**
     * La phase prend le rang demandé, les autres se resserrent autour d'elle.
     * Un rang au-delà de la cérémonie s'arrête juste avant elle.
     */
    public function move(int $from, int $to): self
    {
        $this->refuseTheCeremony($from);

        $phases = $this->phases;
        $moved = \array_splice($phases, $from, 1);
        \array_splice($phases, \min($to, \count($phases) - 1), 0, $moved);

        return new self($phases);
    }

    /**
     * @return list<PhaseKind>
     */
    public function kinds(): array
    {
        return \array_map(static fn (PhasePlan $phase): PhaseKind => $phase->kind, $this->phases);
    }

    public function has(PhaseKind $kind): bool
    {
        return \in_array($kind, $this->kinds(), true);
    }

    private static function moment(string $raw, string $timezone): ?\DateTimeImmutable
    {
        if ('' === \trim($raw)) {
            return null;
        }

        $moment = \DateTimeImmutable::createFromFormat('!'.EventDetails::INPUT_FORMAT, $raw, new \DateTimeZone($timezone));

        return false === $moment ? throw new InvalidSetup('Une heure de phase ne se lit pas.') : $moment;
    }

    private function refuseTheCeremony(int $index): void
    {
        if (!isset($this->phases[$index])) {
            throw new InvalidSetup('Cette phase n\'est plus au programme.');
        }

        if (PhaseKind::Ceremony === $this->phases[$index]->kind) {
            throw new InvalidSetup('La cérémonie reste en dernier : elle ne se déplace ni ne se retire.');
        }
    }

    private function swap(int $a, int $b): self
    {
        $phases = $this->phases;
        [$phases[$a], $phases[$b]] = [$phases[$b], $phases[$a]];

        return new self(\array_values($phases));
    }
}
