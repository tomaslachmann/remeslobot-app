<?php

namespace Tests\Support\People;

use App\Domain\People\Identifiers\Phone\PhoneRegion;

final readonly class FixedPhoneRegion implements PhoneRegion
{
    public function __construct(private string $region) {}

    public function current(): string
    {
        return $this->region;
    }
}
