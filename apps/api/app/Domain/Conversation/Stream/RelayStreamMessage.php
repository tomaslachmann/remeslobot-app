<?php

namespace App\Domain\Conversation\Stream;

use App\Domain\Company\Membership;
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

    /**
     * Pošle zprávu aplikacím všech aktivních členů firmy z kontextu, až po commitu.
     *
     * @param  array<string, mixed>  $message
     */
    public static function toMembers(string $companyId, array $message): void
    {
        foreach (Membership::activeUserIds() as $userId) {
            dispatch(new self($companyId, $userId, $message))->afterCommit();
        }
    }

    public function handle(ConversationStream $stream): void
    {
        $stream->publish($this->companyId, $this->userId, $this->message);
    }
}
