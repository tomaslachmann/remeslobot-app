<?php

namespace App\Domain\Conversation\Changes\Sentences\FromData;

use App\Domain\Conversation\Changes\ChangeSentence;
use App\Domain\Conversation\Changes\ChangesSince;
use App\Support\Time\LocalDate;

/**
 * Věta o změnách od Minule, kterou skládá kód z čísel, bez modelu (ticket #220 to dovoluje):
 * „Od včera se stalo 9 věcí, 3 čekají na tebe.“, „Od minula nic nového.“ Odkdy se počítá, říká
 * den firmy, kdy řemeslník rozhovor naposledy viděl: dnes „Od minula“, včera „Od včera“, dřív
 * datum („Od 28. 10.“).
 */
final readonly class DataChangeSentence implements ChangeSentence
{
    public function say(ChangesSince $changes, LocalDate $today): string
    {
        $since = self::since($changes->seenOn, $today);
        if ($changes->things === 0) {
            return "{$since} nic nového.";
        }
        $sentence = $since.' '.trans_choice('se stala :count věc|se staly :count věci|se stalo :count věcí', $changes->things, [], 'cs');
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
