<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Les heures claires de la partie (#139).
 *
 * Deux bornes réglées dans la configuration, lues dans le fuseau de la partie :
 * l'écran est clair de la première à la seconde, sombre le reste du temps. Ni
 * le réglage de l'appareil ni l'heure du soleil n'entrent en compte — c'est
 * cette indifférence qui fait basculer toute la salle au même moment.
 *
 * La borne du matin est atteinte, celle du soir ne l'est pas : à 8 h pile il
 * fait jour, à 19 h pile il fait nuit. Sans cette asymétrie, une plage de 8 h à
 * 19 h compterait deux fois l'instant de bascule.
 */
final readonly class Daylight
{
    /**
     * @param string $from  la borne du matin, au format `HH:MM`
     * @param string $until la borne du soir, au format `HH:MM`
     */
    public function __construct(
        private string $from,
        private string $until,
        private \DateTimeZone $timezone,
    ) {
    }

    public function theme(\DateTimeImmutable $instant): Theme
    {
        $local = $instant->setTimezone($this->timezone);

        $morning = $this->boundOn($local, $this->from);
        $evening = $this->boundOn($local, $this->until);

        return $local >= $morning && $local < $evening ? Theme::Light : Theme::Dark;
    }

    /**
     * Les prochaines bascules, dans l'ordre. Le serveur les rend à l'écran, qui
     * n'a plus qu'à armer un minuteur : aucun calcul de fuseau ne part au
     * navigateur.
     *
     * @return list<Switchover>
     */
    public function switches(\DateTimeImmutable $instant, int $howMany): array
    {
        $local = $instant->setTimezone($this->timezone);
        $day = $local;
        $switches = [];

        // Deux bornes par jour : on avance de jour en jour jusqu'à en avoir
        // assez. Le nombre demandé est petit, la boucle est courte.
        while (\count($switches) < $howMany) {
            foreach ([[$this->from, Theme::Light], [$this->until, Theme::Dark]] as [$bound, $brings]) {
                $at = $this->boundOn($day, $bound);

                if ($at > $local && \count($switches) < $howMany) {
                    $switches[] = new Switchover($at, $brings);
                }
            }

            $day = $day->modify('+1 day');
        }

        return $switches;
    }

    /**
     * La borne, posée sur le jour local donné. Passer par la date locale plutôt
     * que par un décalage fixe est ce qui fait qu'un changement d'heure ne
     * déplace pas la borne à la pendule de la salle.
     */
    private function boundOn(\DateTimeImmutable $local, string $bound): \DateTimeImmutable
    {
        $at = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s',
            $local->format('Y-m-d').' '.$bound.':00',
            $this->timezone,
        );

        // La configuration a déjà refusé de compiler sur une borne qui ne
        // s'écrit pas « HH:MM » : on n'arrive ici qu'avec une heure lisible.
        if (false === $at) {
            throw new \LogicException(\sprintf('La borne « %s » ne se lit pas comme une heure.', $bound));
        }

        return $at;
    }
}
