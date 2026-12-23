<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Budget\TurnBudget;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\AnswerSchemaTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Vynucená odpověď na konci tahu (návrh §1.3, #1068): režim odpověď bez nástroje předat nemůže
 * ({@see TurnFinish::answer()}), tak jádro zopakuje totéž volání modelu se schématem odpovědi nástroje
 * na odpověď ({@see TurnTools::answerSchema()}) a bez volání nástrojů ({@see Prompt::answering()}).
 * Odpověď se uloží jako krok `model_reply` a její JSON jde stejnou cestou jako volání nástroje
 * ({@see ToolCalls}: brána, kontrola v nástroji, předání režimem) s běžným klíčem volání z jejího kroku
 * (`turn:{turn_id}:{krok}:0`). Průběh se nestreamuje: je to JSON, ne text pro člověka.
 *
 * Před vynuceným voláním se hlídá strop útraty tahu ({@see TurnBudget}, #1273): po vyčerpání se nevynucuje a tah skončí
 * zálohou {@see FallbackReason::TurnBudget}.
 *
 * Vynutit jde i na pojistce kol ({@see TurnRounds}), když to režim chce ({@see TurnMode::atRoundGuard()}): rozhovor pak
 * končí výsledky nástrojů poslední odpovědi a vynucené volání jde nad ním.
 *
 * Nejvýš jedno volání za tah: po něm se model už nevolá, ani po pádu. Obnovený tah pozná vynucenou
 * odpověď podle schématu v uloženém requestu ({@see forced()}) a jen dokončí její volání; po selhaném
 * vynuceném volání (krok `model_failure` s vynuceným requestem) nevynucuje znovu. Co nevyjde (selhání
 * modelu, odpověď mimo schéma, chyba nástroje, režim odpověď zase nepřijme), končí zálohou.
 * Podle režimu ani nástroje se nevětví: nástroj na odpověď a zálohu říká režim.
 */
final readonly class TurnAnswer
{
    public function __construct(
        private TurnAsk $ask,
        private TurnJournal $journal,
        private TurnTools $tools,
        private ToolCalls $calls,
        private TurnStop $stop,
        private TurnBudget $budget,
    ) {}

    /**
     * Je uložený request vynucená odpověď? V tahu ji jako jediná nese schéma odpovědi.
     */
    public static function forced(Prompt $prompt): bool
    {
        return $prompt->outputSchema !== null;
    }

    /**
     * Volání nástrojů odpovědi: u vynucené odpovědi její JSON jako volání nástroje, jehož schéma nese,
     * s id z kroku. Odpověď, která nedoběhla (useknutá, odmítnutá), žádné volání nemá; hotovou odpověď
     * ověřil port proti schématu, takže je to JSON objekt.
     *
     * @return list<ToolCall>
     */
    public static function calls(Prompt $prompt, Reply $reply, int $replySeq): array
    {
        if (! self::forced($prompt)) {
            return $reply->toolCalls();
        }

        return $reply->stopReason === StopReason::EndTurn
            ? [new ToolCall("answer_{$replySeq}", (string) $prompt->outputSchema?->name, $reply->text())]
            : [];
    }

    /**
     * Konec tahu podle režimu (`$finish`): chce-li režim odpověď podle schématu ({@see TurnFinish::answer()}), nejvýš
     * jedno vynucené volání nad `$prompt`; když vynutit nejde, zůstane konec `$finish` (jeho záloha). `$reply` je
     * odpověď, kterou tah skončil a která v `$prompt` ještě není; `null`, když `$prompt` končí výsledky nástrojů
     * poslední odpovědi (pojistka kol). `null` = tah skončil, protože přestal platit ({@see TurnStop}).
     */
    public function conclude(AssistantTurn $turn, TurnMode $mode, TurnInputs $inputs, Prompt $prompt, ?Reply $reply, TurnFinish $finish): ?TurnFinish
    {
        if (! $finish->answer) {
            return $finish;
        }
        if ($this->stop->endsCancelled($turn)) {
            return null;
        }
        $tool = $this->forceable($turn, $mode, $reply);

        if ($tool === null) {
            return $finish;
        }
        if ($this->budget->exhausted($turn, $mode)) {
            return TurnFinish::fallBack(FallbackReason::TurnBudget);
        }
        $forced = $this->ask($turn, $prompt, $tool);
        if ($forced instanceof TurnFinish) {
            return $forced;
        }

        return $forced === null ? $finish : $this->resume($turn, $mode, $inputs, ...$forced);
    }

    /**
     * Dokončí vynucenou odpověď (i obnovenou po pádu), pokud tah pořád platí; `null` = tah skončil.
     */
    public function resume(AssistantTurn $turn, TurnMode $mode, TurnInputs $inputs, Prompt $forced, Reply $reply, int $replySeq): ?TurnFinish
    {
        return $this->stop->ends($turn) ? null : $this->settle($turn, $mode, $inputs, $forced, $reply, $replySeq);
    }

    /**
     * Nástroj na odpověď, jehož schéma jde vynutit po odpovědi `$reply` (`null` = výsledky nástrojů); `null` = vynutit
     * nejde: režim nemá nástroj na odpověď se schématem, odpověď volala nástroje (k nim patří jejich výsledky, ne nová
     * odpověď), nebo tah to už zkoušel. Strop útraty tahu ({@see TurnBudget}) se hlídá až u vynutitelné odpovědi, aby
     * záloha {@see FallbackReason::TurnBudget} byla jen tam, kde by se model opravdu zavolal.
     */
    private function forceable(AssistantTurn $turn, TurnMode $mode, ?Reply $reply): ?AnswerSchemaTool
    {
        $name = $mode->answerTool();
        $tool = $name === null ? null : $this->tools->find($name);

        if (! $tool instanceof AnswerSchemaTool || ($reply !== null && $reply->toolCalls() !== []) || $this->tried($turn)) {
            return null;
        }

        return $tool;
    }

    /**
     * Vynucené volání modelu nad `$prompt` se schématem nástroje `$tool`. `null` = model selhal; selhání se neopakuje.
     * Když model neodpovídá (výpadek, #83), tah skončí zálohou, která zákazníkovi nic neposílá.
     * TODO(#83): na výpadek i tady počkat; obnovený tah dnes vynucenou odpověď po selhání neopakuje ({@see tried()}).
     *
     * @return array{Prompt, Reply, int}|TurnFinish|null vynucený prompt, odpověď a pořadí jejího kroku
     */
    private function ask(AssistantTurn $turn, Prompt $prompt, AnswerSchemaTool $tool): array|TurnFinish|null
    {
        $forced = $prompt->answering($this->tools->answerSchema($tool));

        try {
            return [$forced, ...$this->ask->ask($turn, $forced, streams: false)];
        } catch (ModelFailed $failure) {
            Log::warning('Vynucená odpověď tahu selhala, tah skončí zálohou.', ['turn_id' => $turn->id, 'reason' => $failure->getMessage()]);

            return $failure->unavailable ? TurnFinish::fallBack(FallbackReason::ModelUnavailable) : null;
        }
    }

    /**
     * Provede volání vynucené odpovědi (po obnově se stejným klíčem a uloženým rozhodnutím brány) a předá
     * konec režimu. Přijme ho, nebo tah skončí zálohou: důvodem režimu, u další vynucené odpovědi její
     * zálohou, u další výtky stropem vrácených odpovědí. Model se už nevolá.
     *
     * Vrácené odpovědi ({@see TurnEnd::$returned}) jsou jako na konci před vynucením: textovou odpověď,
     * která vynucení spustila, režim s výtkou nevrátil, i když v krocích vypadá jako vrácená.
     */
    private function settle(AssistantTurn $turn, TurnMode $mode, TurnInputs $inputs, Prompt $forced, Reply $reply, int $replySeq): TurnFinish
    {
        $calls = self::calls($forced, $reply, $replySeq);

        if ($calls !== []) {
            $this->calls->run($turn, $mode, $replySeq, $calls, $this->journal->steps($turn));
        }
        $returned = max(0, $this->journal->steps($turn)->returnedAnswers($replySeq) - 1);

        return $mode->finish(new TurnEnd($turn, $inputs, $reply, $returned))->withoutRetry();
    }

    /**
     * Zkoušel tah už vynucenou odpověď, která selhala? Za poslední odpovědí je krok `model_failure`
     * s vynuceným requestem: tah pak spadl v záloze a obnova by jinak vynutila podruhé (a zákazník by
     * po šabloně dostal i odpověď). Nečitelný záznam se bere jako pokus: raději záloha než druhá zpráva.
     */
    private function tried(AssistantTurn $turn): bool
    {
        foreach ($this->journal->steps($turn)->failedCallsSinceLastReply() as $callId) {
            try {
                $call = CompanyContext::run($turn->companyId, fn () => ModelCalls::restore($callId));
            } catch (InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion) {
                return true;
            }
            if (self::forced($call->prompt)) {
                return true;
            }
        }

        return false;
    }
}
