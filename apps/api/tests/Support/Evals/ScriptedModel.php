<?php

namespace Tests\Support\Evals;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceWriter;
use LogicException;

/**
 * Fake model pro testy `evals:run`, který odpovídá podle toho, kdo se ptá: tah parťáka,
 * simulovaný zákazník, věta o změnách (#461), soudce.
 */
final class ScriptedModel
{
    /** @param  array{turn?: list<Reply>, customer?: list<Reply>, sentence?: list<Reply>, judge?: list<Reply>}  $script */
    public static function swap(array $script): FakeModel
    {
        $queues = $script + ['turn' => [], 'customer' => [], 'sentence' => [], 'judge' => []];
        $answer = function (Prompt $prompt) use (&$queues): Reply {
            $who = match (true) {
                $prompt->purpose === Prompt::PURPOSE_TURN => 'turn',
                $prompt->purpose === ChangeSentenceWriter::PURPOSE => 'sentence',
                $prompt->outputSchema?->name === 'customer_message' => 'customer',
                default => 'judge',
            };

            return array_shift($queues[$who]) ?? throw new LogicException("Fake nemá další odpověď pro {$who}.");
        };

        return FakeModel::swap(array_fill(0, 100, $answer));
    }

    public static function customerSays(string $message): Reply
    {
        return Reply::withText(json_encode(['finished' => $message === '', 'message' => $message], JSON_THROW_ON_ERROR));
    }

    /**
     * Odpověď soudce věty o změnách: všechna tvrzení platí, kromě `$other` (číslo tvrzení => verdikt).
     *
     * @param  array<int, string>  $other
     */
    public static function sentenceVerdicts(int $claims, array $other = []): Reply
    {
        $others = [];
        foreach ($other as $claim => $verdict) {
            $others[] = ['claim' => $claim, 'verdict' => $verdict, 'reason' => 'Podle dat.'];
        }

        return Reply::withText(json_encode(['holds' => array_values(array_diff(range(0, $claims - 1), array_keys($other))), 'others' => $others, 'naturalness' => 4], JSON_THROW_ON_ERROR));
    }

    public static function verdict(string $verdict, string $reason = 'Podle rozhovoru.'): Reply
    {
        return Reply::withText(json_encode(['verdict' => $verdict, 'reason' => $reason], JSON_THROW_ON_ERROR));
    }
}
