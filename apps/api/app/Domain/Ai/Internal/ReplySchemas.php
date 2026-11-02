<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Tool;
use InvalidArgumentException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * Lokální kontrola odpovědi proti schématům, jejichž dodržení poskytovatel slíbil: vstup strict
 * nástrojů a odpověď se schématem ({@see Prompt::$outputSchema}). Platí pro každý adaptér
 * včetně {@see FakeModel}, i když poskytovatel strict slibuje (návrh §1.7).
 *
 * Kontroluje jen hotovou odpověď (`end_turn`, `tool_call`); useknutá nebo odmítnutá odpověď
 * schématu odpovídat nemusí a říká to její důvod zastavení. Vstup nestrict nástrojů ověří až ten,
 * kdo nástroj provádí, a chybu vrátí modelu jako výsledek nástroje.
 */
final class ReplySchemas
{
    /**
     * @throws ModelFailed když odpověď schématu neodpovídá
     */
    public static function assertValid(Prompt $prompt, Reply $reply): void
    {
        if (! in_array($reply->stopReason, [StopReason::EndTurn, StopReason::ToolCall], true)) {
            return;
        }

        $strict = [];
        foreach ($prompt->tools as $tool) {
            if ($tool->strict) {
                $strict[$tool->name] = $tool;
            }
        }

        foreach ($reply->toolCalls() as $call) {
            $tool = $strict[$call->name] ?? null;

            if ($tool instanceof Tool) {
                self::check($call->inputJson, $tool->parametersSchema, "vstup nástroje `{$call->name}`");
            }
        }

        if ($prompt->outputSchema !== null && $reply->stopReason === StopReason::EndTurn) {
            self::check($reply->text(), $prompt->outputSchema->schema, "odpověď podle schématu `{$prompt->outputSchema->name}`");
        }
    }

    private static function check(string $json, string $schema, string $what): void
    {
        try {
            $value = JsonObject::decode($json, ucfirst($what));
        } catch (InvalidArgumentException $e) {
            throw ModelFailed::because($e->getMessage(), $e);
        }

        $result = (new Validator)->validate($value, JsonObject::decode($schema, 'Schéma'));
        $error = $result->error();

        if ($error !== null) {
            throw ModelFailed::because(sprintf(
                '%s neodpovídá schématu: %s',
                ucfirst($what),
                JsonObject::encode((object) (new ErrorFormatter)->format($error)),
            ));
        }
    }
}
