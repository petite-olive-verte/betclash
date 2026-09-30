<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\Daylight;
use App\Module\Core\Domain\Switchover;
use App\Module\Core\Domain\Theme;
use App\Module\Core\Entity\Event;
use App\Module\Core\Security\ThemeCookie;
use App\Shared\Config\BetclashConfig;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Qui décide du mode de quel écran (#139).
 *
 * Deux questions, et il faut qu'elles restent deux : **sur un appareil**, le
 * choix du joueur passe avant l'heure ; **sur le mur**, rien ne vient de la
 * requête. Le fragment du mur est rendu dans la requête HTTP de quelqu'un
 * d'autre — le POST du greffier qui saisit une manche fait republier la vue —
 * et cette requête porte le cookie de **son** téléphone. Une résolution
 * unique, lisant la requête, donnerait au mur le réglage du dernier téléphone
 * qui a écrit.
 *
 * Le fuseau est celui de la configuration de l'édition, et non celui de la
 * partie en base : les pages d'avant l'entrée n'ont pas de partie sous la
 * main, et le MVP n'en fait tourner qu'une (doc/13-tickets.md §2).
 */
final readonly class ScreenTheme
{
    /** De quoi tenir un week-end sans jamais recharger. */
    private const int SWITCHES_AHEAD = 4;

    private Daylight $daylight;

    public function __construct(
        BetclashConfig $config,
        private ClockInterface $clock,
        private RequestStack $requests,
    ) {
        // Les trois valeurs ne changent pas d'un écran à l'autre : elles sont
        // celles de l'édition, et `Daylight` est exactement leur assemblage.
        $this->daylight = new Daylight(
            $config->display->lightFrom,
            $config->display->lightUntil,
            new \DateTimeZone($config->event->timezone),
        );
    }

    /** Le téléphone, le desk, et les pages d'avant l'entrée. */
    public function onDevice(): Display
    {
        $request = $this->requests->getCurrentRequest();

        return $this->display(null === $request ? null : ThemeCookie::chosen($request));
    }

    /**
     * Le mur. Personne n'y choisit rien : il suit l'heure de la partie, sauf
     * quand le commissaire l'a forcé depuis « L'écran » — une salle tamisée ou
     * un vidéoprojecteur faible rendent un mur clair illisible.
     */
    public function onWall(Event $event): Display
    {
        return $this->display($event->getMasterTheme());
    }

    private function display(?Theme $chosen): Display
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        // Un écran forcé ne rebascule pas : forcer, c'est sortir de
        // l'automatique. Il n'a donc pas de bascule à venir à armer.
        if (null !== $chosen) {
            return new Display($chosen, []);
        }

        return new Display(
            $this->daylight->theme($now),
            \array_map(
                static fn (Switchover $switch): array => $switch->forScreen(),
                $this->daylight->switches($now, self::SWITCHES_AHEAD),
            ),
        );
    }
}
