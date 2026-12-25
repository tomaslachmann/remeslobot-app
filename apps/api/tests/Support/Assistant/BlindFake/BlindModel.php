<?php

namespace Tests\Support\Assistant\BlindFake;

use App\Domain\Ai\Effort;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use Closure;

/**
 * Slepý fake model (#1661): obal kolem {@see FakeModel}, který před vrácením odpovědi zkontroluje každé
 * volání nástroje. Id ve vstupu (UUID, kurzor, `window_id`, `place_id`) musí být v promptu, který fake dostal;
 * skutečný model nic jiného vidět nemůže. Nález jen zapíše do {@see BlindFake}; test spadne na konci,
 * i když tah chybu spolkne.
 *
 * Kontrola zprávy z rozhovoru s řemeslníkem se ptá i na to, jestli o ni řekl on ({@see InstructedMessageChannel::INSTRUCTED},
 * #2064 D2). Test, kterého se to netýká, připraví jen nálezy a fake za něj doplní „ano“; kdo zkouší vlastní iniciativu,
 * napíše odpověď sám.
 *
 * Nález kontroly potvrdí její opakování týmž verdiktem, dokud si ho test neskriptuje sám ({@see BlindFake::scriptedRepeats()}).
 */
final readonly class BlindModel implements Model
{
    public function __construct(private FakeModel $inner) {}

    public function reply(Prompt $prompt, ?Closure $onEvent = null): Reply
    {
        $confirmed = BlindFake::confirmed($prompt);
        if ($confirmed !== null) {
            return $confirmed;
        }
        $reply = self::instructed($prompt, $this->inner->reply($prompt, $onEvent));
        BlindFake::answered($prompt, $reply);

        foreach ($reply->content as $block) {
            if ($block instanceof ToolCall) {
                BlindFake::inspect($prompt, $block);
            }
        }

        return $reply;
    }

    private static function instructed(Prompt $prompt, Reply $reply): Reply
    {
        $schema = $prompt->outputSchema === null ? [] : json_decode($prompt->outputSchema->schema, true, flags: JSON_THROW_ON_ERROR);
        $answer = json_decode($reply->text(), true);
        if (! isset($schema['properties'][InstructedMessageChannel::INSTRUCTED]) || ! is_array($answer)) {
            return $reply;
        }
        // Důvod odpovědi kód nečte ({@see ClaimCheck::REASON_SUFFIX}); schéma ho chce, test ho psát nemusí.
        $filled = [...$answer, InstructedMessageChannel::INSTRUCTED.ClaimCheck::REASON_SUFFIX => 'test', InstructedMessageChannel::INSTRUCTED => $answer[InstructedMessageChannel::INSTRUCTED] ?? true];

        return new Reply([new Text(json_encode($filled, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))], $reply->stopReason, $reply->usage, $reply->callId);
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort = null): void
    {
        $this->inner->assertSupports($thinking, $effort);
    }
}
