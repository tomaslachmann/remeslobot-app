<?php

namespace Tests\Support\Evals;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\DictatedMessage\DictatedMessageCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceWriter;
use Closure;
use LogicException;

/**
 * Fake model pro testy `evals:run`, který odpovídá podle toho, kdo se ptá: tah parťáka,
 * kontrola odpovědi zákazníkovi (#1208), simulovaný zákazník, věta o změnách (#461), kontrola zprávy z diktátu (#181), kontrola vlastní zprávy zákazníkovi (`write_customer`, #2064), soudce.
 */
final class ScriptedModel
{
    /** @param  array{turn?: list<Reply|Closure(Prompt): Reply>, check?: list<Reply>, customer?: list<Reply>, sentence?: list<Reply>, dictation_check?: list<Reply>, message_check?: list<Reply>}  $script */
    public static function swap(array $script): FakeModel
    {
        $queues = $script + ['turn' => [], 'check' => [], 'customer' => [], 'sentence' => [], 'dictation_check' => [], 'message_check' => []];
        $answer = function (Prompt $prompt) use (&$queues): Reply {
            $who = match (true) {
                $prompt->purpose === Prompt::PURPOSE_TURN => 'turn',
                $prompt->purpose === CustomerReplyCheck::NAME => 'check',
                $prompt->purpose === ChangeSentenceWriter::PURPOSE => 'sentence',
                $prompt->purpose === DictatedMessageCheck::NAME => 'dictation_check',
                $prompt->purpose === InitiatedMessageCheck::NAME => 'message_check',
                $prompt->outputSchema?->name === 'customer_message' => 'customer',
                default => throw new LogicException('Fake nezná volání: soudce se v evalech přes port nevolá.'),
            };

            $next = array_shift($queues[$who]) ?? throw new LogicException("Fake nemá další odpověď pro {$who}.");

            return $next instanceof Closure ? $next($prompt) : $next;
        };

        return FakeModel::swap(array_fill(0, 100, $answer));
    }

    public static function customerSays(string $message): Reply
    {
        return Reply::withText(json_encode(['finished' => $message === '', 'message' => $message], JSON_THROW_ON_ERROR));
    }
}
