<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;

/** Výsledek nástroje po založení karty: obecné „čeká“ a text karty, který skládá kód (#1685, #1696). */
final class CardInResults
{
    /** `$prefix` je věta před textem karty (třeba „čeká“ s poznámkou o nahrazené kartě), `$suffix` věta za ním (jak kartu schválit, #1810). */
    public static function said(string $cardText, string $prefix = ProposeDecision::PENDING, string $suffix = ''): string
    {
        return $prefix.' '.sprintf(CardInResult::ON_CARD, $cardText).($suffix === '' ? '' : ' '.$suffix);
    }
}
