<?php

namespace Tests\Support\Signatures\Commands;

use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;

/** Sleva: s podpisem i po povolení oblasti peníze. */
final readonly class GiveDiscount implements AlwaysConfirm, ConcernsNoCustomer, RequiresSignature
{
    use SignedTestCommand;
}
