<?php

namespace App\Domain\Rules\Kinds\NeverInitiate;

use App\Domain\Jobs\JobCustomer;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\ActPeople;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Judgement;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\RuleTarget;

/**
 * Co o úkonu říká dohoda „nikdy nezahajuj“ ({@see NeverInitiateKind}, #260): zprávu, kterou Bára zákazníkovi zahajuje
 * sama, zakáže; odpovědi, předání ani zprávy řemeslníka se netýká. Která dohoda zprávu s tématem zakazuje, říká
 * {@see NeverInitiateRules::forbidding()}.
 *
 * - Téma, které není z kódu (vlastní text, u kterého ho označila Bára), se nepočítá: takovou zprávu drží zákaz na
 *   jakékoli téma (orchestrátor 23. 11. 2026; ADR 0051, invariant 3). Kontrola smíšenou zprávu (termín a k tomu doplatek
 *   zálohy s tématem `appointments`) chytila jen v 1 ze 3 běhů (živý běh #1405).
 * - Zprávu se zakázkou drží i dohoda na rozsahu té zakázky (#260 b2), a to i když zakázka mezitím přešla na jiného
 *   zákazníka. Povolení na zakázce platí, jen dokud patří zákazníkovi úkonu ({@see JobCustomer::is()}): cizí zakázka
 *   jeho zákaz nepřebije, proto rozhodnou i jeho dohody bez ní. U ostatních lidí úkonu rozhodují jen jejich dohody bez
 *   zakázky.
 */
final readonly class NeverInitiateJudge implements Judge
{
    public function __construct(private NeverInitiateRules $rules) {}

    public function judge(Act $act): ?Judgement
    {
        if (! $act->initiatesMessage()) {
            return null;
        }
        $topic = $act->topicTrusted ? $act->topic : null;
        $people = ActPeople::of($act);
        $customer = array_key_last($people);
        foreach ($people as $index => $person) {
            $about = $index === $customer ? $act->jobId : null;
            $forbidding = $this->rules->forbidding(RuleTarget::forCustomer($person, $about), $topic)
                ?? ($about === null || JobCustomer::is($about, $person?->id) ? null : $this->rules->forbidding(RuleTarget::forCustomer($person), $topic));
            if ($forbidding !== null) {
                return new Judgement(new Reason(Execution::Deny, $forbidding, $person?->id));
            }
        }

        return null;
    }
}
