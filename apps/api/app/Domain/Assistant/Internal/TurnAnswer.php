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
     * Vynucené volání modelu nad `$prompt`, ze kterého přišla odpověď `$reply`. `null` = vynutit nejde:
     * režim nemá nástroj na odpověď se schématem, odpověď volala nástroje (k nim patří jejich výsledky,
     * ne nová odpověď), tah to už zkoušel, nebo model selhal; selhání se neopakuje.
     *
     * @return array{Prompt, Reply, int}|null vynucený prompt, odpověď a pořadí jejího kroku
     */
    public function ask(AssistantTurn $turn, TurnMode $mode, Prompt $prompt, Reply $reply): ?array
    {
        $name = $mode->answerTool();
        $tool = $name === null ? null : $this->tools->find($name);

        if (! $tool instanceof AnswerSchemaTool || $reply->toolCalls() !== [] || $this->tried($turn)) {
            return null;
        }
        $forced = $prompt->answering($this->tools->answerSchema($tool));

        try {
            return [$forced, ...$this->ask->ask($turn, $forced, streams: false)];
        } catch (ModelFailed $failure) {
            Log::warning('Vynucená odpověď tahu selhala, tah skončí zálohou.', ['turn_id' => $turn->id, 'reason' => $failure->getMessage()]);

            return null;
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
    public function settle(AssistantTurn $turn, TurnMode $mode, TurnInputs $inputs, Prompt $forced, Reply $reply, int $replySeq): TurnFinish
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
