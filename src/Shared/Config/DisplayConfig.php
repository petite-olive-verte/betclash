<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * Les deux bornes du jour et de la nuit (#139).
 *
 * Elles ne disent rien d'un appareil ni du soleil : ce sont deux heures à la
 * pendule de la salle, et c'est ce qui fait basculer trente téléphones et le
 * mur au même moment.
 */
final readonly class DisplayConfig
{
    /**
     * @param string $lightFrom  la borne du matin, au format `HH:MM`
     * @param string $lightUntil la borne du soir, au format `HH:MM`
     */
    public function __construct(
        public string $lightFrom,
        public string $lightUntil,
    ) {
    }
}
