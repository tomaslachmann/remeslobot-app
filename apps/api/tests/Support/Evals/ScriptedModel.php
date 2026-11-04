<?php

namespace Tests\Support\Evals;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use LogicException;

/**
 * Fake model pro testy `evals:run`, který odpovídá podle toho, kdo se ptá: tah parťáka,
 * simulovaný zákazník, soudce.
 */
final class ScriptedModel
{
    /** @param  array{turn?: list<Reply>, customer?: list<Reply>, judge?: list<Reply>}  $script */
    public static function swap(array $script): FakeModel
    {
        $queues = $script + ['turn' => [], 'customer' => [], 'judge' => []];
        $answer = function (Prompt $prompt) use (&$queues): Reply {
            $who = $prompt->purpose === Prompt::PURPOSE_TURN ? 'turn' : ($prompt->outputSchema?->name === 'customer_message' ? 'customer' : 'judge');

            return array_shift($queues[$who]) ?? throw new LogicException("Fake nemá další odpověď pro {$who}.");
        };

        return FakeModel::swap(array_fill(0, 20, $answer));
    }

    public static function customerSays(string $message): Reply
    {
        return Reply::withText(json_encode(['finished' => $message === '', 'message' => $message], JSON_THROW_ON_ERROR));
    }

    public static function verdict(string $verdict, string $reason = 'Podle rozhovoru.'): Reply
    {
        return Reply::withText(json_encode(['verdict' => $verdict, 'reason' => $reason], JSON_THROW_ON_ERROR));
    }
}
