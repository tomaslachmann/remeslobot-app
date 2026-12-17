<?php

namespace App\Domain\Assistant\Budget;

use App\Domain\Ai\Calls\CallCost;
use App\Domain\Ai\Calls\CallMeasurement;
use App\Domain\Ai\Calls\CallMeter;
use App\Domain\Ai\Calls\CallMeters;
use App\Domain\Ai\Prompt;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Support\Logging\SafeLog;
use Closure;
use Throwable;

/**
 * Útrata tahu za volání, která krok tahu nezapíše (#196): měřič portu ({@see CallMeter}) připojený po dobu
 * práce tahu ({@see self::during()}). Volání stranou (kontrola tvrzení, kontrola částek na konci tahu, volání
 * z nástrojů, karanténa před tahem) připíše celou cenou, volání modelu tahu jen rozdíl mezi útratou firmy
 * a cenou záznamu (odhad modelu mimo ceník): cenu záznamu připisuje krok tahu ({@see TurnJournal::recordReply()}).
 * Cena je ta, kterou počítá útrata firmy ({@see CallCost}), takže strop tahu a stropy firmy vidí totéž.
 *
 * Měřič volání nebrání: co strop tahu vyčerpá, uvidí smyčka před dalším voláním modelu tahu ({@see TurnBudget}).
 * Zápis útraty je best-effort: rozbitý zápis nesmí shodit zaplacené volání, jen se nahlásí.
 */
final readonly class TurnSpendMeter implements CallMeter
{
    private function __construct(
        private AssistantTurn $turn,
        private TurnJournal $journal,
        private CallCost $cost,
    ) {}

    /**
     * Pustí `$work` (práci tahu `$turn`) s připojeným měřičem.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @param-immediately-invoked-callable $work
     */
    public static function during(AssistantTurn $turn, Closure $work): mixed
    {
        $meter = new self($turn, app(TurnJournal::class), app(CallCost::class));

        return app(CallMeters::class)->during($meter, $work);
    }

    public function admit(Prompt $prompt): void {}

    public function measured(Prompt $prompt, CallMeasurement $call): void
    {
        try {
            $spent = $this->cost->microUsd($prompt, $call);
            $recorded = $prompt->purpose === Prompt::PURPOSE_TURN && $call->recordId !== null ? ($call->costMicroUsd ?? 0) : 0;
            $this->journal->addSpend($this->turn, $spent - $recorded);
        } catch (Throwable $e) {
            SafeLog::report($e);
        }
    }
}
