<?php

namespace App\Domain\Assistant\Modes\Tradesman;

use App\Domain\Ai\Stream\Done;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\Failed;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Conversation\Stream\ConversationStream;
use App\Domain\Conversation\Stream\StreamMessage;

/**
 * Stream odpovědi parťáka do aplikace řemeslníka během tahu (návrh §1.7: `text_delta` jen
 * řemeslníkovi v aplikaci). Kousky textu slučuje, aby jeden tah neposlal gateway stovky požadavků:
 * odešle je nejdřív po {@see self::INTERVAL_MS} od posledního odeslání, zbytek s `done` nebo
 * `error`. Volání nástrojů aplikace nevidí, jejich výsledek přijde jako záznam rozhovoru.
 *
 * Relé je jedno na volání modelu. Když gateway zprávu nepřevezme, relé do konce volání mlčí:
 * tah na ni nečeká a aplikace dočte rozhovor po kurzoru `seq`.
 */
final class TurnRelay
{
    /** Nejkratší odstup dvou odeslaných kousků textu (moje volba, implementace). */
    public const int INTERVAL_MS = 100;

    private string $pending = '';

    private float $sentAt = 0.0;

    private bool $silent = false;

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
            if ((hrtime(true) / 1e6) - $this->sentAt >= self::INTERVAL_MS) {
                $this->flush();
            }

            return;
        }

        if ($event instanceof Done || $event instanceof Failed) {
            $this->flush();
            $this->send($event);
        }
    }

    private function flush(): void
    {
        if ($this->pending !== '') {
            $this->send(new TextDelta($this->pending));
            $this->pending = '';
        }
    }

    private function send(Event $event): void
    {
        if ($this->silent) {
            return;
        }
        $this->sentAt = hrtime(true) / 1e6;
        $this->silent = ! $this->stream->publish($this->companyId, $this->userId, StreamMessage::turnEvent($this->turnId, $event));
    }
}
