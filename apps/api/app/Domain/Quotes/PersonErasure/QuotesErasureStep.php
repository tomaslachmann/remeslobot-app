<?php

namespace App\Domain\Quotes\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Jobs\Job;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use App\Domain\Quotes\JobStatus\DeclineQuotesOfLostJob;

/**
 * Krok výmazu člověka pro nabídky jeho zakázek (#296): odeslaná nabídka, která čeká na odpověď, se odmítne a zařazený
 * odkaz na ni stáhne, stejně jako u ztracené zakázky ({@see DeclineQuotesOfLostJob}). Platí i pro zakázku, kterou výmaz
 * zruší, a pro dokončenou: přijetí v portálu by zrušenou zakázku vymazaného znovu otevřelo (#2050). Koncept, přijatá ani
 * jinak uzavřená nabídka se nemění.
 *
 * Zakázka se zamyká před nabídkou, jako u odeslání a přijetí nabídky.
 */
final readonly class QuotesErasureStep implements ErasureStep
{
    public function name(): string
    {
        return 'quotes';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        foreach (Job::query()->whereIn('customer_person_id', $personIds)->orderBy('id')->lock('for no key update')->get() as $job) {
            DeclineQuotesOfLostJob::declineSent($context, $job->id);
        }
    }
}
