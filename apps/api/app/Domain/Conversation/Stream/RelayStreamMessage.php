<?php

namespace App\Domain\Conversation\Stream;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Předá zprávu streamu aplikacím uživatele mimo transakci konzumenta (fronta `default`). Neopakuje
 * se: zpráva, kterou gateway nepřevzala, nevadí, aplikace dočte rozhovor po kurzoru `seq` a návrhy
 * po obnově výpisu.
 */
final class RelayStreamMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * @param  array<string, mixed>  $message
     */
    public function __construct(
        public string $companyId,
        public string $userId,
        public array $message,
    ) {}

    public function handle(ConversationStream $stream): void
    {
        $stream->publish($this->companyId, $this->userId, $this->message);
    }
}
