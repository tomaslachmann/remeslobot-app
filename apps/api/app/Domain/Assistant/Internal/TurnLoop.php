<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantTurn;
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
 * {@see ToolOutcome::$endsTurn}), nebo tah nedojde na strop volání nástrojů režimu.
 *
 * Rozpracovaný tah pokračuje od posledního kroku `model_reply`: rozhovor složí ze záznamu toho
 * volání modelu (kodekem portu, {@see TurnRestore}), model znovu nevolá, dokud nejsou hotové nástroje té odpovědi.
 *
 * Konec tahu předá režim ({@see TurnMode::finish()}). Když odpověď vrátí s výtkou (#923), dostane ji
 * Bára jako další zprávu tahu a smyčka běží dál, i s nástroji, dokud režim konec nepřijme; nejvýš
 * {@see self::MAX_RETURNED_ANSWERS}krát, pak tah skončí zálohou stropu vrácených odpovědí.
 *
 * Co řemeslník dopíše, než tah znovu zavolá model ({@see TurnMode::takesInputsMidTurn()}), přijde
 * jako další zpráva uživatele v obalu vrstvy 6 a řemeslník dostane jednu odpověď (#844). Rozsah
 * vstupů tahu se posune až s uloženou odpovědí toho volání: obnova tak vstupy najde v záznamu
 * volání a nevezme je dvakrát, a když se odpověď neuložila, vezme je znovu poprvé.
 *
 * Odpověď bez nástroje, kterou režim předat nemůže, smí režim vynutit schématem nástroje na odpověď
 * ({@see TurnFinish::answer()}): nejvýš jedno volání za tah, i po obnově ({@see TurnAnswer}).
 *
 * Co tah sám nezvládne, končí zálohou s důvodem ({@see FallbackReason}) na jediném místě
 * ({@see self::fallBack()}): řemeslník dostane návrh předání s odkazy, režim předá, co předává
 * zákazníkovi, a tah skončí podle modulu důvodu. Podle režimu, nástroje, rozhodnutí brány
 * ani důvodu se nevětví.
 */
final readonly class TurnLoop
{
    /**
     * Kolikrát nejvýš smí režim v jednom tahu vrátit odpověď k přepsání ({@see TurnFinish::retry()}).
     * Kolikrát vracet, rozhoduje režim; jádro jen hlídá, aby další pokusy neplatily volání modelu bez
     * konce, obdobně stropu nástrojů. Dva: nejvíc, co dnes režim potřebuje, je jeden další pokus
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
                $this->end($turn, $subject, $inputs, $this->finishForced($turn, $mode, $inputs, $prompt, $reply, $replySeq));

                return;
            }
        }

        do {
            while ($reply->toolCalls() !== []) {
                if ($this->stopped($turn)) {
                    return;
                }
                [$results, $endsTurn] = $this->calls->run($turn, $mode, $replySeq, $reply->toolCalls(), $steps);

                if ($endsTurn) {
                    break;
                }
                $steps = $this->journal->steps($turn);
                $calls = $this->calls->counted($mode, $steps);
                $prompt = $prompt->followedBy(Message::assistant($reply), $this->context->toolResults($mode, $calls, ...$results));

                if ($this->calls->exhausted($mode, $calls)) {
                    $this->fallBack($turn, $subject, $inputs, FallbackReason::ToolLimit);

                    return;
                }
                $arrived = $this->arrived($turn, $subject, $mode);
                $shifts = ! $arrived->isEmpty();

                if ($shifts) {
                    $prompt = $prompt->followedBy(CompanyContext::run($turn->companyId, fn () => $this->context->inputs($arrived)));
                }
                if ($this->endedAs($turn, $this->stop->cancelled($turn))) {
                    return;
                }
                [$reply, $replySeq] = $this->ask->ask($turn, $prompt, arrivedIds: array_map(fn (TurnInput $input) => $input->id, $arrived->items));

                if ($shifts) {
                    $turn = $this->journal->current($turn);
                    $inputs = $this->inputs($turn, $subject);
                }
            }

            if ($this->endedAs($turn, $this->stop->cancelled($turn))) {
                return;
            }
            $returned = $this->journal->steps($turn)->returnedAnswers($replySeq);
            $finish = $mode->finish(new TurnEnd($turn, $inputs, $reply, $returned));

            if ($finish->retry !== null && $returned >= self::MAX_RETURNED_ANSWERS) {
                $finish = $finish->withoutRetry();
            }
            if ($finish->retry !== null) {
                if ($this->endedAs($turn, $this->stop->cancelled($turn))) {
                    return;
                }
                [$prompt, $reply, $replySeq] = $this->retry($turn, $prompt, $reply, $finish->retry);
            }
        } while ($finish->retry !== null);

        $this->end($turn, $subject, $inputs, $finish->answer ? $this->forceAnswer($turn, $mode, $inputs, $prompt, $reply, $finish) : $finish);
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
     * Režim chce odpověď podle schématu nástroje na odpověď ({@see TurnFinish::answer()}): nejvýš jedno
     * vynucené volání ({@see TurnAnswer}); když vynutit nejde, záloha režimu. `null` = tah skončil.
     */
    private function forceAnswer(AssistantTurn $turn, TurnMode $mode, TurnInputs $inputs, Prompt $prompt, Reply $reply, TurnFinish $finish): ?TurnFinish
    {
        if ($this->endedAs($turn, $this->stop->cancelled($turn))) {
            return null;
        }
        $forced = $this->answer->ask($turn, $mode, $prompt, $reply);

        return $forced === null ? $finish : $this->finishForced($turn, $mode, $inputs, ...$forced);
    }

    /** Dokončí vynucenou odpověď, pokud tah pořád platí; `null` = skončil. */
    private function finishForced(AssistantTurn $turn, TurnMode $mode, TurnInputs $inputs, Prompt $forced, Reply $reply, int $replySeq): ?TurnFinish
    {
        return $this->stopped($turn) ? null : $this->answer->settle($turn, $mode, $inputs, $forced, $reply, $replySeq);
    }

    /**
     * Režim vrátil odpověď s výtkou ({@see TurnMode::finish()}): Bára ji dostane jako další zprávu tahu
     * a odpoví znovu. Vrátit jde jen odpověď bez volání nástrojů: k volání by chyběly výsledky a tvar
     * rozhovoru to nepustí ({@see Prompt::followedBy()}).
     *
     * @return array{Prompt, Reply, int}
     */
    private function retry(AssistantTurn $turn, Prompt $prompt, Reply $reply, string $rebuke): array
    {
        $prompt = $prompt->followedBy(Message::assistant($reply), Message::user($rebuke));

        return [$prompt, ...$this->ask->ask($turn, $prompt)];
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
        if ($this->stopped($turn)) {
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
        $this->journal->finish($turn, $failed ? TurnState::Failed : TurnState::Done, $failed ? $error ?? $reason->value : null);
    }

    /**
     * Tah přestal platit ({@see TurnStop}): skončí bez odpovědi i bez předání stavem, který řekl
     * `TurnStop`. Znovu ho otevře konzument vrácení přiřazení, až zavře karty, ať nový tah nad tím,
     * co v místnosti zbylo, kartu z cizích zpráv nevidí a odpověď, která mezitím odešla, se neopakuje.
     *
     * @phpstan-impure
     */
    private function stopped(AssistantTurn $turn): bool
    {
        return $this->endedAs($turn, $this->stop->state($turn));
    }

    /**
     * Tah skončí stavem `$state`; bez stavu běží dál.
     *
     * @phpstan-impure
     */
    private function endedAs(AssistantTurn $turn, ?TurnState $state): bool
    {
        if ($state === null) {
            return false;
        }
        $this->journal->finish($turn, $state);

        return true;
    }
}
