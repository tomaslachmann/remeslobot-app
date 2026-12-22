<?php

namespace Tests\Support\Signatures\Commands;

use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\RequiresSignature;

/** Smazání; vždy kartou s podpisem i po povolení oblasti (zakladatel 25. 11. 2026), proto bez značky povolení. */
final readonly class DeleteRecord implements ConcernsNoCustomer, RequiresSignature
{
    use SignedTestCommand;
}
