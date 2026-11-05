<?php

namespace Tests\Support\Signatures\Commands;

use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\GrantReplacesSignature;

/** Vystavit a odeslat fakturu: bez povolení s podpisem, po povolení oblasti peníze ji Bára provede sama. */
final readonly class IssueInvoice implements ConcernsNoCustomer, GrantReplacesSignature
{
    use SignedTestCommand;
}
