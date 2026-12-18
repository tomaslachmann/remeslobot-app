<?php

namespace App\Domain\Assistant\Modes\Tradesman\Thinking;

use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\Calls\RecordedCall;
use App\Domain\Ai\LatinOnly;
use App\Domain\Ai\StopReason;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnSteps;
use App\Domain\Assistant\Modes\Tradesman\Totals\TotalsCheck;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

/**
 * Co si parťák v tahu promýšlel (#705): text, který napsal před voláním nástrojů, a jak dlouho to
 * trvalo, od začátku tahu do začátku volání, které píše odpověď (nebo do konce posledního volání
 * modelu, které volá nástroj). Skládá se z deníku tahu, takže obnovený tah dostane totéž. O tom, co
 * je přemýšlení, rozhoduje jen volání nástroje, ne obsah textu (ADR 0041). Záznam volání, který
 * nejde přečíst, ve stopě chybí, odpověď tím neutrpí.
 */
final readonly class TurnThinking
{
    private const string SEPARATOR = "\n\n";

    public function __construct(private TurnJournal $journal, private TotalsCheck $totals) {}

    /**
     * Přemýšlení, které se smí přiložit k tomu, co tah řemeslníkovi předal (odpověď, poslední blok); `null` = žádné.
     * Přemýšlení kontrolou nejde, a proto ho nedostane tah, ve kterém mohlo nést částku bez opory: tah, který sečetl
     * peníze ({@see TotalsCheck}, #923), a tah, který vrátil odpověď k přepsání (výtka kontroly, useknutí; #1717):
     * úvaha z odmítnutého i opraveného pokusu se může opírat o zamítnutou částku a v historii by byla jako řečená.
     */
    public function kept(AssistantTurn $turn): ?EntryThinking
    {
        $steps = $this->journal->steps($turn);
        $returned = $steps->returnedAnswers((int) $steps->lastReply()?->seq) > 0;

        return $returned || $this->totals->summed($turn) ? null : $this->of($turn);
    }

    /** `null` = tah nástroj nevolal, nebo před ním nic nenapsal. */
    public function of(AssistantTurn $turn): ?EntryThinking
    {
        $steps = $this->journal->steps($turn);
        // I poslední odpověď: tah, který došel na pojistku kol, končí voláním nástroje a její text je přemýšlení.
        // TODO(#214): `finish()` s textem u tahu ukončeného nástrojem by dal stejný text do odpovědi i do přemýšlení.
        $ids = $steps->replyCallIds();
        $calls = $ids === [] ? [] : CompanyContext::run($turn->companyId, fn () => ModelCalls::readable(...$ids));
        $texts = array_filter(array_map($this->text(...), $calls), fn (string $text) => $text !== '');

        if ($texts === []) {
            return null;
        }
        $until = $this->until($turn, $steps, $calls);

        return new EntryThinking(implode(self::SEPARATOR, $texts), max(0, (int) round($turn->startedAt->diffInMilliseconds($until))));
    }

    /**
     * Kdy přemýšlení skončilo: začátkem volání, které píše odpověď. Skončil-li tah voláním nástroje
     * (strop), odpověď už nepřijde a přemýšlení trvalo do konce posledního volání modelu.
     *
     * @param  list<RecordedCall>  $calls
     */
    private function until(AssistantTurn $turn, TurnSteps $steps, array $calls): CarbonImmutable
    {
        $reply = $steps->lastReply();
        $last = $calls === [] ? null : $calls[array_key_last($calls)];

        if ($reply !== null && $last !== null && $last->id === $reply->model_call_id && $this->callsTool($last)) {
            return $reply->created_at;
        }

        return $steps->lastCallStartedAt() ?? $turn->startedAt;
    }

    /**
     * Text volání, které skončilo voláním nástroje (stejné kritérium jako relé); jinak prázdný. Text s písmenem mimo
     * latinku se neukládá (#1209): u volání s nástrojem ho model přepsat nemůže, přemýšlení tedy zůstane prázdné.
     */
    private function text(RecordedCall $call): string
    {
        $text = $call->reply !== null && $this->callsTool($call) ? trim($call->reply->text()) : '';

        return LatinOnly::in($text) === null ? $text : '';
    }

    private function callsTool(RecordedCall $call): bool
    {
        return $call->reply?->stopReason === StopReason::ToolCall;
    }
}
