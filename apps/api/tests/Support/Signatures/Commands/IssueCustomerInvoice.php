<?php

namespace Tests\Support\Signatures\Commands;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\People\Person;
use Tests\Support\Risk\RiskActions;

/** Faktura konkrétnímu zákazníkovi: povolení nahradí podpis jen v rozsahu tohoto zákazníka. */
final readonly class IssueCustomerInvoice implements ConcernsCustomer, GrantReplacesSignature, HasTargets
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

    public function effect(): Effect
    {
        return Effect::Internal;
    }

    public function targets(): array
    {
        return [new Target(Person::ref($this->customer), Relation::Subject)];
    }

    public function handle(ActionContext $context): array
    {
        RiskActions::$executed[] = self::class;

        return ['done' => self::class];
    }
}
