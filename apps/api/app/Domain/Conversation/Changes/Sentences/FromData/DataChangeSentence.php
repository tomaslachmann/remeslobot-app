<?php

namespace App\Domain\Conversation\Changes\Sentences\FromData;

use App\Domain\Conversation\Changes\ChangeSentence;
use App\Domain\Conversation\Changes\ChangesSince;
use App\Support\Time\LocalDate;

/**
 * Věta o změnách, kterou skládá kód z čísel, bez modelu (ticket #220 to dovoluje). Odkdy se počítá:
 * od Minule podle dne firmy, kdy řemeslník rozhovor viděl (dnes „Od minula“, včera „Od včera“,
 * dřív datum), bez Minule od začátku dneška („Dnes …“, zakladatel 4. 11. 2026 v #220). Na konci
 * řekne, kolik návrhů na řemeslníka čeká.
 */
final readonly class DataChangeSentence implements ChangeSentence
{
    public function say(ChangesSince $changes, LocalDate $today): string
    {
        if (! $changes->started) {
            // TODO(#303): úplný start patří seznámení; do té doby se parťák jen zeptá
            // (zakladatel 4. 11. 2026 v #220: „zeptat jestli má něco udělat“).
            return 'Mám něco udělat?';
        }
        $since = $changes->seenOn === null ? 'Dnes' : self::since($changes->seenOn, $today);
        $sentence = $changes->things === 0
            ? "{$since} nic nového"
            : $since.' '.trans_choice('se stala :count věc|se staly :count věci|se stalo :count věcí', $changes->things, [], 'cs');
        if ($changes->waiting > 0) {
            $sentence .= ', '.trans_choice(':count čeká na tebe|:count čekají na tebe|:count čeká na tebe', $changes->waiting, [], 'cs');
        }

        return $sentence.'.';
    }

    private static function since(LocalDate $seenOn, LocalDate $today): string
    {
        if ($seenOn->compare($today) >= 0) {
            return 'Od minula';
        }

        return $seenOn->compare($today->previous()) === 0 ? 'Od včera' : sprintf('Od %d. %d.', $seenOn->day, $seenOn->month);
    }
}
