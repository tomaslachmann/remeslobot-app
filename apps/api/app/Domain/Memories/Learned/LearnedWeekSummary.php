<?php

namespace App\Domain\Memories\Learned;

use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Rules\Activities\OptionalActivity;

/**
 * Činnost „týdenní shrnutí“ (#2540): co se Bára za týden naučila, připisuje do rozhovoru sama {@see LearnedWeekActivity}.
 * Vypnutím se nic neztratí, paměť i dohody zůstanou v Šuplíku. Znění vět zakladatel 31. 12. 2026.
 */
final readonly class LearnedWeekSummary implements OptionalActivity
{
    public const string NAME = 'learned_week';

    public function name(): string
    {
        return self::NAME;
    }

    /** Zápis do rozhovoru nemá oblast, povolení jedné oblasti se tak shrnutí netýká. */
    public function action(): string
    {
        return AppendEntry::class;
    }

    public function sentence(bool $enabled): string
    {
        return $enabled ? 'Každý pátek mi posílej týdenní shrnutí.' : 'Týdenní shrnutí mi neposílej.';
    }

    /** Bez „jak jsme se domluvili“: odtud nejde poznat, jestli shrnutí vypíná dohoda, nebo jen žádná není. */
    public function staysOff(): string
    {
        return 'Týdenní shrnutí ale dál posílat nebudu.';
    }

    public function endedOff(TradesmanAddress $address): string
    {
        return $address->pick('Dohodu zruším. Týdenní shrnutí začnu posílat, až mi řekneš.', 'Dohodu zruším. Týdenní shrnutí začnu posílat, až mi řeknete.');
    }
}
