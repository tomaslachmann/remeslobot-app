<?php

namespace App\Domain\Ai\Internal\Schemas;

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\SchemaValidator;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Tool;

/**
 * Lokální kontrola odpovědi proti schématům, jejichž dodržení poskytovatel slíbil: vstup strict
 * nástrojů a odpověď se schématem ({@see Prompt::$outputSchema}). Platí pro každý adaptér
 * (volá ji záznam volání), i když poskytovatel strict slibuje (návrh §1.7).
 *
 * Kontroluje jen hotovou odpověď (`end_turn`, `tool_call`); useknutá nebo odmítnutá odpověď
 * schématu odpovídat nemusí a říká to její důvod zastavení. Vstup nestrict nástrojů ověří až ten,
 * kdo nástroj provádí ({@see SchemaValidator}), a chybu vrátí modelu.
 */
final class ReplyCheck
{
    /**
     * @return list<string> porušení; prázdný seznam = odpověď se smí použít
     */
    public static function violations(Prompt $prompt, Reply $reply): array
    {
        if (! in_array($reply->stopReason, [StopReason::EndTurn, StopReason::ToolCall], true)) {
            return [];
        }

        $strict = [];
        foreach (Tool::onlyStrict($prompt->tools) as $tool) {
            $strict[$tool->name] = $tool;
        }

        $violations = [];

        foreach ($reply->toolCalls() as $call) {
            if ($call->inputRejected) {
                continue;
            }

            $tool = $strict[$call->name] ?? null;

            if ($tool !== null) {
                foreach (JsonSchema::violations($tool->parametersSchema, $call->inputJson) as $violation) {
                    $violations[] = "vstup nástroje `{$call->name}`: {$violation}";
                }
            }
        }

        if ($prompt->outputSchema !== null && $reply->stopReason === StopReason::EndTurn) {
            foreach (JsonSchema::violations($prompt->outputSchema->schema, $reply->text()) as $violation) {
                $violations[] = "odpověď podle schématu `{$prompt->outputSchema->name}`: {$violation}";
            }
        }

        return $violations;
    }
}
