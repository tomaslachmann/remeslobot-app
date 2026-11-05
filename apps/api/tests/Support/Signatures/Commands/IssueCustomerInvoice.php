<?php

namespace Tests\Support\Signatures\Commands;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\GrantReplacesSignature;
use Tests\Support\Risk\RiskActions;

/** Faktura konkrétnímu zákazníkovi: povolení nahradí podpis jen v rozsahu tohoto zákazníka. */
final readonly class IssueCustomerInvoice implements ConcernsCustomer, GrantReplacesSignature
{
    public function __construct(public string $customer) {}

    public function customerId(): string
    {
        return $this->customer;
    }

    public function signedMessage(Actor $actor): string
    {
        return self::class.':'.$this->customer;
    }

    public function handle(ActionContext $context): array
    {
        RiskActions::$executed[] = self::class;

        return ['done' => self::class];
    }
}
