<?php

namespace App\Domain\People\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\People\Billing\BillingDetails;

/**
 * Pole fakturačních údajů člověka se změnilo (#48): zápisem, nebo převzetím při sloučení; co pole,
 * to jedna událost (jako u neověřeného kontaktu). Payload jmenuje jen pole, hodnoty jsou osobní
 * údaje (ADR 0040).
 */
final class PersonBillingDetailsChanged implements EventType
{
    public function name(): string
    {
        return 'person.billing_details_changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'person';
    }

    public function payload(): array
    {
        return ['field' => Field::oneOf(...BillingDetails::FIELDS)];
    }
}
