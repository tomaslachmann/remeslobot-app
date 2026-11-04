<?php

namespace App\Domain\Evals\Running;

use App\Domain\Ai\Calls\CallMeasurement;
use App\Domain\Ai\Calls\CallMeter;
use App\Domain\Ai\Calls\CallRecord;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;

/**
 * Útrata eval sady: měřič volání portu ({@see CallMeter}) pro celou sadu. Drží volání
 * právě běžícího běhu (z nich případ čte trajektorii, report cenu a tokeny) a hlídá rozpočet.
 *
 * Rozpočet (`--max-cost`) se hlídá před každým voláním: když by utracené plus nejdražší
 * dosavadní volání přesáhlo strop, model se nezavolá ({@see BudgetExhausted}). Cenu volání
 * předem nezná nikdo, proto odhad podle nejdražšího volání. Je to měkký strop: překročit ho
 * může poslední volání (první projde vždy, kontext v tahu roste, jedno volání drahého modelu
 * může stát víc než celý dosavadní běh) a každý proces má vlastní rozpočet. Tvrdý strop je
 * limit účtu nebo workspace u poskytovatele. Model bez ceníku rozpočet hlídat nedovolí.
 */
final class CallLedger implements CallMeter
{
    private int $spent = 0;

    private int $costliestCall = 0;

    private bool $unpriced = false;

    /** @var list<array{Prompt, CallMeasurement}> */
    private array $run = [];

    /**
     * @param  int|null  $limitMicroUsd  strop útraty celé sady; `null` = bez stropu
     */
    public function __construct(public readonly ?int $limitMicroUsd = null) {}

    public function admit(Prompt $prompt): void
    {
        $this->ensureAffords($this->costliestCall);
    }

    public function measured(Prompt $prompt, CallMeasurement $call): void
    {
        $this->run[] = [$prompt, $call];
        $cost = self::cost($call);

        if ($cost === null) {
            $this->unpriced = true;

            return;
        }
        $this->spent += $cost;
        $this->costliestCall = max($this->costliestCall, $cost);
    }

    /** Začíná nový běh případu: volání předchozího se zapomenou, útrata zůstává. */
    public function begin(): void
    {
        $this->run = [];
    }

    /**
     * Vejde se do rozpočtu ještě útrata `$projected` (další volání, další běh)? Bez stropu vždy.
     *
     * @throws BudgetExhausted když ne
     */
    public function ensureAffords(int $projected): void
    {
        if ($this->limitMicroUsd === null) {
            return;
        }
        if ($this->unpriced) {
            throw BudgetExhausted::unpriced();
        }
        if ($this->spent + $projected > $this->limitMicroUsd) {
            throw BudgetExhausted::wouldExceed($this->spent, $projected, $this->limitMicroUsd);
        }
    }

    public function spent(): int
    {
        return $this->spent;
    }

    /**
     * Útrata celé sady včetně běhu, který rozpočet přerušil; `null`, když některé volání nemá
     * cenu (model bez ceníku).
     */
    public function total(): ?int
    {
        return $this->unpriced ? null : $this->spent;
    }

    /**
     * Volání běžícího běhu v pořadí.
     *
     * @return list<CallMeasurement>
     */
    public function calls(): array
    {
        return array_map(fn (array $entry) => $entry[1], $this->run);
    }

    /**
     * Záznamy volání běžícího běhu ke čtení ({@see CallRecord::measured()}): celý request
     * i response, model, tokeny, útrata a id záznamu, bez tajemství.
     *
     * @return list<array<string, mixed>>
     */
    public function records(): array
    {
        return array_map(fn (array $entry) => CallRecord::measured(...$entry), $this->run);
    }

    /**
     * Id záznamů volání běžícího běhu v pořadí (`null`, když se záznam zapsat nepovedlo).
     *
     * @return list<string|null>
     */
    public function recordIds(): array
    {
        return array_map(fn (CallMeasurement $call) => $call->recordId, $this->calls());
    }

    /**
     * Použité odpovědi běžícího běhu s účelem `$purpose` (tah parťáka: {@see Prompt::PURPOSE_TURN}).
     *
     * @return list<Reply>
     */
    public function replies(string $purpose): array
    {
        $replies = [];

        foreach ($this->run as [$prompt, $call]) {
            $reply = $call->answer();
            if ($prompt->purpose === $purpose && $reply !== null) {
                $replies[] = $reply;
            }
        }

        return $replies;
    }

    /** Poslední volání běžícího běhu. */
    public function last(): ?CallMeasurement
    {
        return $this->run === [] ? null : $this->run[array_key_last($this->run)][1];
    }

    /** Cena běžícího běhu; `null`, když některé volání nemá cenu. */
    public function runCost(): ?int
    {
        $costs = array_map(self::cost(...), $this->calls());

        return in_array(null, $costs, true) ? null : array_sum($costs);
    }

    /** Volání bez usage (spadlo dřív, než něco přišlo) nestálo nic; usage bez ceny = model bez ceníku. */
    private static function cost(CallMeasurement $call): ?int
    {
        return $call->costMicroUsd ?? ($call->usage() === null ? 0 : null);
    }
}
