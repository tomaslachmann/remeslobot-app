<?php

namespace App\Domain\Appointments\Offers\PersonMerge;

use App\Domain\Actions\ActionContext;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Person;
use Illuminate\Support\Facades\DB;

/**
 * Krok sloučení lidí pro nabídnuté časy (#1111): `time_offers` drží člověka přes `restrictOnDelete`
 * (ADR 0040), řádky sloučeného přejdou na výsledného. Nabídka je záznam o tom, co odešlo, nic se
 * neslučuje ani nemaže.
 */
final readonly class TimeOffersMergeStep implements MergeStep
{
    public function name(): string
    {
        return 'time_offers';
    }

    public function merge(ActionContext $context, Person $from, Person $into): void
    {
        DB::table('time_offers')->where('person_id', $from->id)->update(['person_id' => $into->id]);
    }
}
