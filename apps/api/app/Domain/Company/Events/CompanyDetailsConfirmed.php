<?php

namespace App\Domain\Company\Events;

use App\Domain\Company\Details\DetailsSource;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;

/**
 * Řemeslník potvrdil údaje firmy. Jméno, IČO, DIČ ani adresa v payloadu nejsou: u OSVČ jsou to
 * osobní údaje (ADR 0040). Jen verze a odkud údaje jsou.
 */
final class CompanyDetailsConfirmed implements TellsConversation
{
    public function name(): string
    {
        return 'company.details_confirmed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'company';
    }

    public function payload(): array
    {
        return ['version' => Field::integer(), 'source' => Field::oneOf(...DetailsSource::cases())];
    }

    public function toldFacts(array $events): array
    {
        $facts = [];
        foreach ($events as $event) {
            /** @var array{source: string} $payload */
            $payload = $event->payload;
            $facts[$event->id] = ['action' => 'company_details_confirmed', 'source' => $payload['source']];
        }

        return $facts;
    }
}
