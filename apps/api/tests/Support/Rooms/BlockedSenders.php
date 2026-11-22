<?php

namespace Tests\Support\Rooms;

use App\Domain\People\Identifiers\Identifier;
use App\Domain\Rooms\Screening\SenderScreen;

/**
 * Testovací filtr odesílatelů: vyřadí identifikátory ze seznamu (normalizované hodnoty),
 * jako to udělají soukromé kontakty (#44).
 */
final readonly class BlockedSenders implements SenderScreen
{
    /**
     * @param  list<string>  $values
     */
    public function __construct(private array $values, private string $screenName = 'test_blocked') {}

    public function name(): string
    {
        return $this->screenName;
    }

    public function excludes(Identifier $sender, ?string $recipientUserId): bool
    {
        return in_array($sender->value, $this->values, true);
    }
}
