<?php

namespace Tests\Support\Signatures\Commands;

use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;

/** Vystavit a odeslat fakturu: bez povolení s podpisem, po povolení oblasti peníze ji Bára provede sama. */
final readonly class IssueInvoice implements ConcernsNoCustomer, GrantReplacesSignature, HasTargets
{
    use SignedTestCommand;

    public function effect(): Effect
    {
        return Effect::Internal;
    }

    public function targets(): array
    {
        return [];
    }
}
