<?php

namespace Tests\Support\Signatures\Commands;

use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;

/** Změna ceníku; vždy kartou s podpisem i po povolení oblasti (zakladatel 25. 11. 2026), proto bez značky povolení. */
final readonly class ChangePrices implements ConcernsNoCustomer, CustomerNever, RequiresSignature, WithoutArea
{
    use SignedTestCommand;
}
