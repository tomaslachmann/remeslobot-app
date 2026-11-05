<?php

namespace Tests\Support\Signatures\Commands;

use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;

/** Změna ceníku; po povolení oblasti nerozhodnuto (TODO(#58)), proto bez značky povolení. */
final readonly class ChangePrices implements ConcernsNoCustomer, CustomerNever, RequiresSignature
{
    use SignedTestCommand;
}
