<?php

namespace App\Domain\Rules\Kinds\NeverInitiate;

use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Authorization\Ruling;

/**
 * Co o úkonu říká dohoda „nikdy nezahajuj“ ({@see NeverInitiateKind}, #260): zprávu, kterou Bára zahajuje sama, zakáže;
 * odpovědi, předání ani zprávy řemeslníka se netýká. Pro každý cíl úkonu rozhodne jeho nejkonkrétnější dohoda, která
 * o zprávě mluví ({@see NeverInitiateRules::forbiddingAmong()}).
 *
 * Téma, které není z kódu (vlastní text, u kterého ho označila Bára), se nepočítá: takovou zprávu drží zákaz na
 * jakékoli téma (orchestrátor 23. 11. 2026; ADR 0051, invariant 3). Kontrola smíšenou zprávu (termín a k tomu doplatek
 * zálohy s tématem `appointments`) chytila jen v 1 ze 3 běhů (živý běh #1405).
 */
final readonly class NeverInitiateJudge implements Judge
{
    public function __construct(private NeverInitiateRules $rules) {}

    public function judge(Ruling $ruling): array
    {
        if (! $ruling->act->initiatesMessage()) {
            return [];
        }
        $reasons = [];
        foreach ($ruling->targets as $target) {
            $forbidding = $this->rules->forbiddingAmong($ruling->rules(NeverInitiateKind::NAME, $target), $ruling->act->trustedTopics());
            if ($forbidding !== null) {
                $reasons[] = new Reason(Execution::Deny, $forbidding, $target);
            }
        }

        return $reasons;
    }
}
