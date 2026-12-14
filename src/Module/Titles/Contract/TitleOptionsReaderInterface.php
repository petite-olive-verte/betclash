<?php

declare(strict_types=1);

namespace App\Module\Titles\Contract;

/**
 * Les titres qu'une partie peut décerner, tels que l'assistant les propose
 * (#281) : la clé, et le libellé que la salle lira.
 */
interface TitleOptionsReaderInterface
{
    /**
     * @return array<string, string> le libellé de chaque titre, par clé
     */
    public function options(): array;
}
