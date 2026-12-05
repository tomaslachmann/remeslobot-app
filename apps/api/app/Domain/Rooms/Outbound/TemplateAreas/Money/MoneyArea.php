<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Money;

use App\Domain\Actions\Risk\AutonomyLevel;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;

/**
 * Oblast peněz: šablona, která zákazníkovi slibuje nebo potvrzuje něco o penězích. Žádná taková šablona zatím není;
 * oblast už ale jde jmenovat v dohodě „nikdy nezahajuj“ (#260: oblast `appointments`, `money`, `messages`). Na potvrzení,
 * dokud řemeslník oblast nepovolí, jako ostatní oblasti.
 */
final readonly class MoneyArea implements ConfirmUntilGranted, TemplateArea
{
    public const string NAME = 'money';

    public function name(): string
    {
        return self::NAME;
    }

    public function about(): string
    {
        return 'o penězích';
    }

    /** Žádná akce oblast zatím nedeklaruje; TODO(#1613): zařazení akcí do oblasti (blokuje #1612). */
    public function markers(): array
    {
        return [];
    }

    /** Zeptá se: výchozí samostatnost dostala jen oblast termínů (#1791). */
    public function defaultLevel(): AutonomyLevel
    {
        return AutonomyLevel::Ask;
    }
}
