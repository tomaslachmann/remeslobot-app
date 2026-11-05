<?php

namespace Tests\Support\Signatures\Commands;

use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\RequiresSignature;

/** Smazání; po povolení oblasti nerozhodnuto (TODO(#58)), proto bez značky povolení. */
final readonly class DeleteRecord implements ConcernsNoCustomer, RequiresSignature
{
    use SignedTestCommand;
}
