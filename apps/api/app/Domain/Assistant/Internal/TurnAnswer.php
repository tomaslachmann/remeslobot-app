<?php

namespace App\Domain\Assistant\Internal;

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
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * Vynucená odpověď na konci tahu (návrh §1.3, #1068): režim odpověď bez nástroje předat nemůže
 * ({@see TurnFinish::answer()}), tak jádro zopakuje totéž volání modelu bez nástrojů se schématem
 * odpovědi nástroje na odpověď ({@see TurnTools::answerSchema()}); na modelech 5.5 jde strukturu vynutit
 * výstupním schématem, ne volbou nástroje. Odpověď se uloží jako krok `model_reply` a její JSON jde
 * stejnou cestou jako volání nástroje ({@see ToolCalls}: brána, kontrola v nástroji, předání režimem)
 * s běžným klíčem volání z jejího kroku (`turn:{turn_id}:{krok}:0`).
 *
 * Nejvýš jedno volání za tah: po něm se model už nevolá, ani po pádu. Obnovený tah pozná vynucenou
 * odpověď podle schématu v uloženém requestu ({@see forced()}) a jen dokončí její volání. Co nevyjde
 * (selhání modelu, odpověď mimo schéma, chyba nástroje, režim odpověď zase nepřijme), končí zálohou.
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
     * s id z kroku. Odpověď, která nedoběhla nebo není JSON objekt, žádné volání nemá.
     *
     * @return list<ToolCall>
     */
    public static function calls(Prompt $prompt, Reply $reply, int $replySeq): array
    {
        if (! self::forced($prompt)) {
            return $reply->toolCalls();
        }
        if ($reply->stopReason !== StopReason::EndTurn) {
            return [];
        }
        try {
            $reply->outputObject();
        } catch (UnexpectedValueException) {
            return [];
        }

        return [new ToolCall("answer_{$replySeq}", (string) $prompt->outputSchema?->name, $reply->text())];
    }

    /**
     * Vynucené volání modelu nad `$prompt`, ze kterého přišla odpověď `$reply`. `null` = vynutit nejde:
     * režim nemá nástroj na odpověď se schématem, odpověď volala nástroje (k nim patří jejich výsledky,
     * ne nová odpověď), nebo model selhal; selhání se neopakuje.
     *
     * @return array{Prompt, Reply, int}|null vynucený prompt, odpověď a pořadí jejího kroku
     */
    public function ask(AssistantTurn $turn, TurnMode $mode, Prompt $prompt, Reply $reply): ?array
    {
        $name = $mode->answerTool();
        $tool = $name === null ? null : $this->tools->find($name);

        if (! $tool instanceof AnswerSchemaTool || $reply->toolCalls() !== []) {
            return null;
        }
        $forced = $prompt->answering($this->tools->answerSchema($tool));

        try {
            return [$forced, ...$this->ask->ask($turn, $forced)];
        } catch (ModelFailed $failure) {
            Log::warning('Vynucená odpověď tahu selhala, tah skončí zálohou.', ['turn_id' => $turn->id, 'reason' => $failure->getMessage()]);

            return null;
        }
    }

    /**
     * Provede volání vynucené odpovědi (po obnově se stejným klíčem a uloženým rozhodnutím brány) a předá
     * konec režimu. Přijme ho, nebo tah skončí zálohou: důvodem režimu, u další vynucené odpovědi její
     * zálohou, u další výtky stropem vrácených odpovědí. Model se už nevolá.
     */
    public function settle(AssistantTurn $turn, TurnMode $mode, TurnInputs $inputs, Prompt $forced, Reply $reply, int $replySeq): TurnFinish
    {
        $calls = self::calls($forced, $reply, $replySeq);

        if ($calls !== []) {
            $this->calls->run($turn, $mode, $replySeq, $calls, $this->journal->steps($turn));
        }

        return $mode->finish(new TurnEnd($turn, $inputs, $reply, $this->journal->steps($turn)->returnedAnswers($replySeq)))->withoutRetry();
    }
}
