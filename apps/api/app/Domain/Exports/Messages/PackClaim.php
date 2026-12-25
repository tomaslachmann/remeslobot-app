<?php

namespace App\Domain\Exports\Messages;

use App\Domain\Company\Company;
use App\Domain\Exports\Actions\SharePack;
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
    /** Balík vznikl před koncem svého měsíce: věta pro řemeslníka, platí i po něm. */
    public const string BEFORE_MONTH_END = 'Balík vznikl před koncem měsíce, je v něm jen to, co bylo do té doby zapsané.';

    private function __construct(public CarbonImmutable $month, public bool $incomplete, public bool $beforeMonthEnd) {}

    /** Volá se ve firmě exportu. */
    public static function of(CompanyExport $export): self
    {
        return new self(CarbonImmutable::parse((string) $export->month, 'UTC'), $export->missing > 0, self::early($export));
    }

    /** Vznikl balík dřív, než jeho měsíc skončil (den v pásmu firmy), takže nemusí nést celý měsíc? Volá se ve firmě exportu. */
    private static function early(CompanyExport $export): bool
    {
        return Company::current()->timezone->localDate($export->created_at)->firstOfMonth()->compare(self::monthOf($export)) <= 0;
    }

    /**
     * Balík, který se neposílá a místo něj se sestaví nový: je z doby před koncem měsíce, který už skončil, nebo ho účetní
     * nedostala a podklady se od přípravy změnily ({@see AccountantPack::changed()}; UC-3 story #72: „balík se složí znovu,
     * stará karta propadne“). K odeslanému balíku přibylý doklad nese další balík jako doplněk. Volá se ve firmě exportu.
     */
    public static function outdated(CompanyExport $export): bool
    {
        return (self::early($export) && Company::current()->today()->firstOfMonth()->compare(self::monthOf($export)) > 0)
            || (SharePack::messageWith($export->id) === null && AccountantPack::changed($export));
    }

    private static function monthOf(CompanyExport $export): LocalDate
    {
        return LocalDate::fromString((string) $export->month);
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
