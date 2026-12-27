<?php

namespace Tests\Support\Evals;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceWriter;
use App\Domain\PriceList\Photos\PricePhotoReader;
use Closure;
use LogicException;
use Tests\Support\Assistant\ReplyTurns;

/**
 * Fake model pro testy `evals:run`, který odpovídá podle toho, kdo se ptá: tah parťáka,
 * kontrola odpovědi zákazníkovi (#1208), simulovaný zákazník, věta o změnách (#461), kontrola zprávy zákazníkovi ze slov řemeslníka (#181, jedna kontrola #2064), čtení ceníku z fotky (#63), soudce.
 */
final class ScriptedModel
{
    /** @param  array{turn?: list<Reply|Closure(Prompt): Reply>, check?: list<Reply>, customer?: list<Reply>, sentence?: list<Reply>, message_check?: list<Reply>, price_photo?: list<Reply>}  $script */
    public static function swap(array $script): FakeModel
    {
        $queues = $script + ['turn' => [], 'check' => [], 'customer' => [], 'sentence' => [], 'message_check' => [], 'price_photo' => []];
        $answer = function (Prompt $prompt) use (&$queues): Reply {
            // Kontrola částek v rozhovoru s řemeslníkem (i u zápisu řečené částky, #2378) projde, scénáře evalů ji neskriptují.
            if ($prompt->purpose === ConversationAnswerCheck::NAME) {
                return ReplyTurns::checkPasses();
            }
            $who = match (true) {
                $prompt->purpose === Prompt::PURPOSE_TURN => 'turn',
                $prompt->purpose === CustomerReplyCheck::NAME => 'check',
                $prompt->purpose === ChangeSentenceWriter::PURPOSE => 'sentence',
                $prompt->purpose === InitiatedMessageCheck::NAME => 'message_check',
                $prompt->purpose === PricePhotoReader::PURPOSE => 'price_photo',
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
