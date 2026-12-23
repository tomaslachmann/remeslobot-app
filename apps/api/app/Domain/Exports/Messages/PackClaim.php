<?php

namespace App\Domain\Exports\Messages;

use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use LogicException;

/**
 * Tvrzení šablony {@see PackSentTemplate}: za který měsíc balík je, jestli v něm něco chybí a jestli vznikl před koncem
 * měsíce. Skládá ho kód z exportu.
 */
final readonly class PackClaim implements TemplateClaim
{
    private function __construct(public CarbonImmutable $month, public bool $incomplete, public bool $beforeMonthEnd) {}

    /** Volá se ve firmě exportu. */
    public static function of(CompanyExport $export): self
    {
        return new self(CarbonImmutable::parse((string) $export->month, 'UTC'), $export->missing > 0, AccountantPack::beforeMonthEnd($export));
    }

    /** Měsíc balíku slovy: „říjen 2026“. */
    public function spokenMonth(): string
    {
        return self::spoken(LocalDate::fromString($this->month->format('Y-m-d')));
    }

    /** Měsíc s rokem česky („říjen 2026“). */
    public static function spoken(LocalDate $month): string
    {
        $formatter = new IntlDateFormatter('cs_CZ', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, 'LLLL yyyy');
        $text = $formatter->format(new DateTimeImmutable((string) $month, new DateTimeZone('UTC')));

        return is_string($text) ? $text : throw new LogicException('Měsíc nejde napsat česky.');
    }
}
