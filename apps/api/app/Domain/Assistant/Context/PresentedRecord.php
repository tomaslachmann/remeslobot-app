<?php

namespace App\Domain\Assistant\Context;

final readonly class PresentedRecord
{
    public function __construct(public string $id, public RecordPresentation $shown) {}
}
