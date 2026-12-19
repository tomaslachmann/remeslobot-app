<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\LatinOnly;
use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Budget\TurnBudget;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Fallbacks\TurnFallbacks;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Assistant\TurnHandoff;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/**
 * Smyčka tahu (návrh §1.3): model → odpověď uložená jako krok → nástroje přes bránu → model …,
 * dokud model neskončí bez nástrojů nebo některé volání tah neukončí (konec podle režimu,
 * {@see ToolOutcome::$endsTurn}), nebo tah nedojde na pojistku kol jádra ({@see TurnRounds}, #1274; hlídá se před
 * každým dalším voláním modelu tahu, ve všech režimech stejně). Jak tah na pojistce skončí (záloha, nebo vynucená
 * odpověď), říká režim ({@see TurnMode::atRoundGuard()}).
 *
 * Rozpracovaný tah pokračuje od posledního kroku `model_reply`: rozhovor složí ze záznamu toho
 * volání modelu (kodekem portu, {@see TurnRestore}), model znovu nevolá, dokud nejsou hotové nástroje té odpovědi.
 *
 * Odpověď s písmenem mimo latinku ({@see LatinOnly}, #1209) režim nedostane: jde zpět Báře k přepsání stejným mechanismem
 * jako výtka režimu, se stejným stropem a zálohou.
 *
 * Konec tahu předá režim ({@see TurnMode::finish()}). Když odpověď vrátí s výtkou (#923), dostane ji
 * Bára jako další zprávu tahu (u výtky jen jmenovaných tvrzení i s tím, co zůstává, {@see ReturnedAnswer}) a smyčka
 * běží dál, i s nástroji, dokud režim konec nepřijme; nejvýš
 * {@see self::MAX_RETURNED_ANSWERS}krát, pak tah skončí zálohou stropu vrácených odpovědí.
 *
 * Co řemeslník dopíše, než tah znovu zavolá model ({@see TurnMode::takesInputsMidTurn()}), přijde
 * jako další zpráva uživatele v obalu vrstvy 6 a řemeslník dostane jednu odpověď (#844). Rozsah
 * vstupů tahu se posune až s uloženou odpovědí toho volání: obnova tak vstupy najde v záznamu
 * volání a nevezme je dvakrát, a když se odpověď neuložila, vezme je znovu poprvé.
 *
 * Odpověď bez nástroje, kterou režim předat nemůže, smí režim vynutit schématem nástroje na odpověď
 * ({@see TurnFinish::answer()}): nejvýš jedno volání za tah, i po obnově ({@see TurnAnswer}). Tah, který
 * přestal platit, končí na jednom místě ({@see TurnStop}).
 *
 * Před každým voláním modelu tahu smyčka čte útratu tahu proti stropu útraty tahu režimu ({@see TurnBudget}, #1273):
 * po vyčerpání se model tahu už nezavolá (vynucenou odpověď hlídá {@see TurnAnswer}) a tah skončí zálohou
 * {@see FallbackReason::TurnBudget}. Útrata tahu počítá i volání stranou (kontroly tvrzení, volání z nástrojů, #196);
 * ta strop nezastaví a doběhnou, viz {@see TurnBudget}.
 *
 * Co tah sám nezvládne, končí zálohou s důvodem ({@see FallbackReason}) na jediném místě
 * ({@see self::fallBack()}) a důvod zůstane v deníku tahu (`assistant_turns.fallback_reason`): řemeslník dostane
 * návrh předání s odkazy, režim předá, co předává zákazníkovi, a tah skončí podle modulu důvodu. Podle režimu,
 * nástroje, rozhodnutí brány ani důvodu se nevětví.
 */
final readonly class TurnLoop
{
    /**
     * Kolikrát nejvýš smí režim v jednom tahu vrátit odpověď k přepsání ({@see TurnFinish::retry()}).
     * Kolikrát vracet, rozhoduje režim; jádro jen hlídá, aby další pokusy neplatily volání modelu bez
     * konce, obdobně pojistce kol ({@see TurnRounds}). Dva: nejvíc, co dnes režim potřebuje, je jeden další pokus
     * (kontrola částek v rozhovoru), druhý je rezerva, aby pojistka nebyla jeho pravidlem.
     */
    public const int MAX_RETURNED_ANSWERS = 2;

    public function __construct(
        private TurnAsk $ask,
        private TurnJournal $journal,
        private TurnContext $context,
        private TurnModes $modes,
        private TurnFallbacks $fallbacks,
        private ToolCalls $calls,
        private TurnHandoff $handoff,
        private TurnQuestion $questions,
        private TurnSources $sources,
        private TurnStop $stop,
        private TurnRestore $restore,
        private TurnAnswer $answer,
        private TurnBudget $budget,
        private ReturnedAnswer $returnedAnswer,
    ) {}

    public function run(AssistantTurn $turn, TurnSubject $subject): void
    {
        $mode = $this->modes->of($turn->mode);
        $inputs = $this->inputs($turn, $subject);

        if ($inputs->isEmpty()) {
            $this->fallBack($turn, $subject, $inputs, FallbackReason::InputsGone);

            return;
        }
        if ($this->journal->reopened($turn)) {
            $this->journal->finish($turn, TurnState::Done);

            return;
        }
        $steps = $this->journal->steps($turn);
        $last = $steps->lastReply();

        if ($last === null) {
            if ($this->endsOverBudget($turn, $subject, $inputs, $mode)) {
                return;
            }
            $prompt = CompanyContext::run($turn->companyId, fn () => $this->context->build($turn, $subject, $inputs));
            [$reply, $replySeq] = $this->ask->ask($turn, $prompt);
        } else {
            try {
                [$prompt, $reply] = $this->restore->resumed($turn, (string) $last->model_call_id);
            } catch (InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion $e) {
                $this->fallBack($turn, $subject, $inputs, FallbackReason::UnrecoverableRecord, 'Rozpracovaný tah nejde obnovit: '.$e->getMessage());

                return;
            }
            $replySeq = $last->seq;

            if (TurnAnswer::forced($prompt)) {
                $this->end($turn, $subject, $inputs, $this->answer->resume($turn, $mode, $inputs, $prompt, $reply, $replySeq));

                return;
            }
        }

        do {
            while ($reply->toolCalls() !== []) {
                if ($this->stop->ends($turn)) {
                    return;
                }
                [$results, $endsTurn] = $this->calls->run($turn, $mode, $replySeq, $reply->toolCalls(), $steps);

                if ($endsTurn) {
                    break;
                }
                $steps = $this->journal->steps($turn);
                $tally = $this->calls->tally($mode, $steps);
                $prompt = $prompt->followedBy(Message::assistant($reply), $this->context->toolResults($mode, $tally, $reply, ...$results));

                if (TurnRounds::reached($prompt)) {
                    $this->atLimit($turn, $subject, $inputs, $mode, $prompt, null);

                    return;
                }
                $arrived = $this->arrived($turn, $subject, $mode);
                $shifts = ! $arrived->isEmpty();

                if ($shifts) {
                    $prompt = $prompt->followedBy(CompanyContext::run($turn->companyId, fn () => $this->context->inputs($arrived)));
                }
                if ($this->stop->endsCancelled($turn) || $this->endsOverBudget($turn, $subject, $inputs, $mode)) {
                    return;
                }
                [$reply, $replySeq] = $this->ask->ask($turn, $prompt, arrivedIds: array_map(fn (TurnInput $input) => $input->id, $arrived->items));

                if ($shifts) {
                    $turn = $this->journal->current($turn);
                    $inputs = $this->inputs($turn, $subject);
                }
            }

            if ($this->stop->endsCancelled($turn)) {
                return;
            }
            $returned = $this->journal->steps($turn)->returnedAnswers($replySeq);
            $foreign = LatinOnly::in($reply->text());
            $finish = $foreign !== null ? TurnFinish::retry(LatinOnly::rebuke($foreign)) : $mode->finish(new TurnEnd($turn, $inputs, $reply, $returned));

            if ($finish->retry !== null) {
                // Text vrácené odpovědi už odtekl proudem a záznam ho mít nebude (i když další pokus nepřijde).
                $this->ask->retract($turn);
            }
            if ($finish->retry !== null && $returned >= self::MAX_RETURNED_ANSWERS) {
                $finish = $finish->withoutRetry();
            }
            if ($finish->retry !== null) {
                // Vrátit jde jen odpověď bez volání nástrojů: k volání by chyběly výsledky ({@see Prompt::followedBy()}).
                $rebuked = $prompt->followedBy(Message::assistant($reply), Message::user($this->returnedAnswer->message($turn, $finish)));

                if (TurnRounds::reached($rebuked)) {
                    $this->atLimit($turn, $subject, $inputs, $mode, $prompt, $reply);

                    return;
                }
                if ($this->stop->endsCancelled($turn) || $this->endsOverBudget($turn, $subject, $inputs, $mode)) {
                    return;
                }
                $prompt = $rebuked;
                [$reply, $replySeq] = $this->ask->ask($turn, $prompt);
            }
        } while ($finish->retry !== null);

        $this->end($turn, $subject, $inputs, $this->answer->conclude($turn, $mode, $inputs, $prompt, $reply, $finish));
    }

    /** Vyčerpal tah strop útraty tahu? Pak skončí zálohou stropu a vrátí `true`: model tahu se už nezavolá. */
    private function endsOverBudget(AssistantTurn $turn, TurnSubject $subject, TurnInputs $inputs, TurnMode $mode): bool
    {
        if (! $this->budget->exhausted($turn, $mode)) {
            return false;
        }
        $this->fallBack($turn, $subject, $inputs, FallbackReason::TurnBudget);

        return true;
    }

    /** Konec tahu podle režimu: záloha s důvodem, nebo hotovo; `null` = tah už skončil, protože přestal platit. */
    private function end(AssistantTurn $turn, TurnSubject $subject, TurnInputs $inputs, ?TurnFinish $finish): void
    {
        if ($finish?->fallback !== null) {
            $this->fallBack($turn, $subject, $inputs, $finish->fallback);
        } elseif ($finish !== null) {
            $this->journal->finish($turn, TurnState::Done);
        }
    }

    /**
     * Konec na pojistce kol ({@see TurnRounds}): jak říká režim ({@see TurnMode::atRoundGuard()}).
     * `$reply` je odpověď, kterou režim vrátil s výtkou a která v `$prompt` ještě není; `null`, když `$prompt` končí
     * výsledky nástrojů. Zrušený tah nic nezapíše, ani tenhle konec (stejně jako před `finish()`).
     */
    private function atLimit(AssistantTurn $turn, TurnSubject $subject, TurnInputs $inputs, TurnMode $mode, Prompt $prompt, ?Reply $reply): void
    {
        if ($this->stop->endsCancelled($turn)) {
            return;
        }
        $this->end($turn, $subject, $inputs, $this->answer->conclude($turn, $mode, $inputs, $prompt, $reply, $mode->atRoundGuard($turn)));
    }

    /**
     * Ukončí běžící tah zálohou bez dalšího volání modelu (vyčerpané pokusy jobu, strop převzetí).
     */
    public function abandon(AssistantTurn $turn, TurnSubject $subject, FallbackReason $reason): void
    {
        $this->fallBack($turn, $subject, $this->inputs($turn, $subject), $reason);
    }

    private function inputs(AssistantTurn $turn, TurnSubject $subject): TurnInputs
    {
        $channels = $this->modes->of($turn->mode)->sources();

        return CompanyContext::run($turn->companyId, fn () => $this->sources->of($turn)->inputs($turn, $subject, $channels));
    }

    /** Vstupy, které přišly po posledním vstupu tahu; režim, který je za běhu nebere, žádné. */
    private function arrived(AssistantTurn $turn, TurnSubject $subject, TurnMode $mode): TurnInputs
    {
        return $mode->takesInputsMidTurn()
            ? CompanyContext::run($turn->companyId, fn () => $this->sources->of($turn)->arrived($turn, $subject, $mode->sources()))
            : new TurnInputs([], null);
    }

    /**
     * Záloha: nejdřív řemeslník dostane návrh předání (s tím, jestli zákazník dostane šablonu,
     * rozhodnutým předem), pak zákazník od režimu, co mu režim předává, a tah skončí podle
     * modulu důvodu. Po pádu kdekoli uprostřed se dá zopakovat: návrh i zpráva zákazníkovi mají
     * klíč tahu a stejný obsah.
     *
     * Předání nevznikne, když modulu důvodu stačí otázka ({@see TurnFallback::questionSuffices()})
     * a tah ji má ({@see TurnQuestion::askedIn()}): položil otázku, jejíž obsah předání nahrazuje,
     * nebo odkázal na otázku, která už čeká (`waiting_for`, s jakýmkoli obsahem, který registr zná).
     * Rozhodují moduly zálohy a obsahu, ne druh. Nevznikne ani po předané odpovědi
     * ({@see TurnMode::answered()}): tah spadl až po ní a řemeslník nemá co řešit.
     */
    private function fallBack(AssistantTurn $turn, TurnSubject $subject, TurnInputs $inputs, FallbackReason $reason, ?string $error = null): void
    {
        if ($this->stop->ends($turn)) {
            return;
        }
        $fallback = $this->fallbacks->of($reason);
        $mode = $this->modes->of($turn->mode);
        $notify = $fallback->tellsCustomer() && $this->sources->of($turn)->templateOnFallback() && $mode->notifiesCustomer($turn, $inputs);
        if (! $mode->answered($turn) && (! $fallback->questionSuffices() || ! $this->questions->askedIn($turn))) {
            $this->handoff->ask($turn, $reason, $notify, $this->restore->pendingTools($turn));
        }

        if ($notify) {
            $mode->fallBack($turn, $inputs, $fallback);
        }
        $mode->afterFallback($turn);
        $failed = $fallback->failed();
        $this->journal->finish($turn, $failed ? TurnState::Failed : TurnState::Done, $failed ? $error ?? $reason->value : null, $reason);
    }
}
