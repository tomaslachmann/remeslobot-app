<?php

namespace App\Domain\Exports\Messages;

use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/** Tvrzení šablony {@see PackSentTemplate}: za který měsíc balík je a jestli v něm něco chybí. Skládá ho kód z exportu. */
final readonly class PackClaim implements TemplateClaim
{
    private function __construct(public CarbonImmutable $month, public bool $incomplete) {}

    public static function of(CompanyExport $export): self
    {
        return new self(CarbonImmutable::parse((string) $export->month, 'UTC'), $export->missing > 0);
    }

    /** Měsíc balíku slovy: „říjen 2026“. */
    public function spokenMonth(): string
    {
        return AccountantPack::spoken(LocalDate::fromString($this->month->format('Y-m-d')));
    }
}
