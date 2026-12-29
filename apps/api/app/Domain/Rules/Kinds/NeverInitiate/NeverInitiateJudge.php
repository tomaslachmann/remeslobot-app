<?php

namespace App\Domain\Rules\Kinds\NeverInitiate;

use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Authorization\Ruling;
use App\Domain\Rules\Kinds\MessageAreas;

/**
 * Co o úkonu říká dohoda „nikdy nezahajuj“ ({@see NeverInitiateKind}, #260): zprávu, kterou Bára zahajuje sama, zakáže;
 * odpovědi, předání ani zprávy řemeslníka se netýká. Pro každý cíl úkonu hlasuje každá dohoda, která o zprávě mluví
 * ({@see NeverInitiateRules::speaking()}): zákaz ji drží, dohoda, která zákaz ruší („Novákovi piš“), jen ruší zákaz
 * méně přesné dohody a sama zprávu nepovolí.
 *
 * Téma, které není z kódu (vlastní text, u kterého ho označila Bára), se nepočítá: o takové zprávě mluví dohoda o
 * jakémkoli tématu (orchestrátor 23. 11. 2026; ADR 0051, invariant 3). Kontrola smíšenou zprávu (termín a k tomu doplatek
 * zálohy s tématem `appointments`) chytila jen v 1 ze 3 běhů (živý běh #1405).
 */
final readonly class NeverInitiateJudge implements Judge
{
    public function __construct(private NeverInitiateRules $rules, private MessageAreas $areas) {}

    public function judge(Ruling $ruling): array
    {
        if (! $ruling->act->initiatesMessage()) {
            return [];
        }
        $reasons = [];
        foreach ($ruling->targets as $target) {
            foreach ($this->rules->speaking($ruling->rules(NeverInitiateKind::NAME, $target), $ruling->act->trustedTopics()) as $rule) {
                $forbids = $rule->params['forbids'] === true;
                $reasons[] = new Reason($forbids ? Execution::Deny : null, $rule, $target, lifts: ! $forbids, speaksOnlyOf: $this->areas->ownTexts());
            }
        }

        return $reasons;
    }
}
