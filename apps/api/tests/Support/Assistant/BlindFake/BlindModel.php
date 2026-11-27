<?php

namespace Tests\Support\Assistant\BlindFake;

use App\Domain\Ai\Effort;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\ToolCall;
use Closure;

/**
 * Slepý fake model (#1661): obal kolem {@see FakeModel}, který před vrácením odpovědi zkontroluje každé
 * volání nástroje. Id ve vstupu (UUID, kurzor, `window_id`, `place_id`) musí být v promptu, který fake dostal;
 * skutečný model nic jiného vidět nemůže. Nález jen zapíše do {@see BlindFake}; test spadne na konci,
 * i když tah chybu spolkne.
 */
final readonly class BlindModel implements Model
{
    public function __construct(private FakeModel $inner) {}

    public function reply(Prompt $prompt, ?Closure $onEvent = null): Reply
    {
        $reply = $this->inner->reply($prompt, $onEvent);

        foreach ($reply->content as $block) {
            if ($block instanceof ToolCall) {
                BlindFake::inspect($prompt, $block);
            }
        }

        return $reply;
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort = null): void
    {
        $this->inner->assertSupports($thinking, $effort);
    }
}
