<?php

namespace App\Domain\Assistant\Modes\Tradesman;

use App\Domain\Ai\Stream\Done;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\Failed;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Stream\ToolCallStart;
use App\Domain\Conversation\Stream\ConversationStream;
use App\Domain\Conversation\Stream\StreamMessage;
use Closure;

/**
 * Stream volání modelu do aplikace řemeslníka během tahu (návrh §1.7, #705). Přemýšlení a odpověď
 * se nesmí plést a co je co, rozhoduje jen to, jestli po textu následovalo volání nástroje; dopředu
 * to nikdo neví. Relé proto text volání drží: při začátku volání nástroje ho pošle jako přemýšlení
 * (`thinking_delta`), při `done` nebo `error` jako odpověď (`text_delta`). Volání nástrojů aplikace
 * nevidí, jejich výsledek přijde jako záznam rozhovoru.
 *
 * Předání je synchronní, ale nesmí brzdit čtení odpovědi modelu: jedno předání čeká nejvýš timeout
 * gateway (0,2 s) a relé je jedno na volání modelu, které takhle předá text a konec, tedy dvě
 * zprávy. Když je gateway nepřevezme, aplikace dočte rozhovor po kurzoru `seq`.
 */
final class TurnRelay
{
    private string $pending = '';

    public function __construct(
        private readonly ConversationStream $stream,
        private readonly string $companyId,
        private readonly string $userId,
        private readonly string $turnId,
    ) {}

    public function __invoke(Event $event): void
    {
        if ($event instanceof TextDelta) {
            $this->pending .= $event->text;

            return;
        }

        if ($event instanceof ToolCallStart) {
            $this->release(fn (string $text) => StreamMessage::thinkingDelta($this->turnId, $text));

            return;
        }

        if ($event instanceof Done || $event instanceof Failed) {
            $this->release(fn (string $text) => StreamMessage::turnEvent($this->turnId, new TextDelta($text)));
            $this->publish(StreamMessage::turnEvent($this->turnId, $event));
        }
    }

    /**
     * Pošle držený text zprávou, kterou z něj složí `$message`.
     *
     * @param  Closure(string): array<string, mixed>  $message
     */
    private function release(Closure $message): void
    {
        if ($this->pending !== '') {
            $this->publish($message($this->pending));
            $this->pending = '';
        }
    }

    /** @param  array<string, mixed>  $message */
    private function publish(array $message): void
    {
        $this->stream->publish($this->companyId, $this->userId, $message);
    }
}
