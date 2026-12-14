<?php

declare(strict_types=1);

namespace App\Module\Titles\Service;

use App\Module\Titles\Contract\TitleOptionsReaderInterface;
use App\Module\Titles\Domain\TitleKey;

/**
 * Les titres que l'assistant propose (#281) : tous ceux dont `TitleKey`
 * connaît la règle, sous le libellé que la salle lira.
 */
final readonly class TitleOptions implements TitleOptionsReaderInterface
{
    public function options(): array
    {
        $options = [];

        foreach (TitleKey::cases() as $key) {
            $options[$key->value] = $key->label();
        }

        return $options;
    }
}
