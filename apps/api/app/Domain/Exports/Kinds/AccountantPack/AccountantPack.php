<?php

namespace App\Domain\Exports\Kinds\AccountantPack;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\ExportKind;
use App\Domain\Exports\Parts\Documents\DocumentsPart;
use App\Domain\Files\Files;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use LogicException;

/**
 * Balík pro účetní za měsíc (CONTEXT: Balík pro účetní, #301): vystavené doklady s PDF a ISDOC a jejich tabulka
 * ({@see PackDocumentsPart}), tabulka nákladů s fotkami účtenek ({@see PackCostsPart}). Měsíc bez dokladů i nákladů
 * balík nemá, budoucí měsíc také ne; za běžící měsíc vznikne a oznámení řekne, že ještě neskončil.
 *
 * TODO(#1624): výsledek nástroje řekne Báře, u kterého dokladu nebo nákladu co chybí (`company_export_items.missing`).
 */
final readonly class AccountantPack implements ExportKind
{
    public const string NAME = 'accountant_pack';

    /** Kód odmítnutí: v měsíci není co balit. */
    public const string EMPTY_MONTH = 'empty_month';

    /** Kód odmítnutí: měsíc ještě nezačal. */
    public const string FUTURE_MONTH = 'future_month';

    /** Výčet toho, co v balíku chybí; čte ho i účetní, proto česky (rozhodnutí zakladatele 22. 12. 2026). */
    private const string MISSING_FILE = 'co-chybi.txt';

    public function __construct(private DocumentsPart $documents, private Files $files) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function admit(?LocalDate $month): LocalDate
    {
        $first = $month?->firstOfMonth() ?? throw new LogicException('Balík pro účetní je vždy za měsíc.');
        if ($first->compare(Company::current()->today()) > 0) {
            throw new Rejection(self::FUTURE_MONTH, 'Balík pro účetní za '.self::spoken($first).' připravit nejde, ten měsíc ještě nezačal.');
        }
        if (! PackDocumentsPart::documents($first)->exists() && ! PackCostsPart::costs($first)->exists()) {
            throw new Rejection(self::EMPTY_MONTH, 'Za '.self::spoken($first).' nejsou žádné vystavené doklady ani náklady, balík pro účetní by byl prázdný.');
        }

        return $first;
    }

    public function parts(CompanyExport $export): array
    {
        $month = self::monthOf($export);

        return [new PackDocumentsPart($this->documents, $month), new PackCostsPart($this->files, $month)];
    }

    public function missingFile(): string
    {
        return self::MISSING_FILE;
    }

    public function readyText(CompanyExport $export): string
    {
        $month = self::monthOf($export);
        $requested = CompanyContext::run($export->company_id, fn (): LocalDate => Company::current()->timezone->localDate($export->created_at));

        return 'Balík pro účetní za '.self::spoken($month).' je připravený. Stáhnout si ho můžeš 24 hodin.'
            .($requested->compare(self::next($month)) < 0 ? ' Měsíc ještě neskončil, je v něm jen to, co je zatím zapsané.' : '')
            .($export->missing > 0 ? ' Něco se do něj nedostalo, seznam je přiložený v balíku.' : '');
    }

    public function failedText(CompanyExport $export): string
    {
        return 'Balík pro účetní za '.self::spoken(self::monthOf($export)).' se nepodařilo připravit. Zkus to prosím znovu.';
    }

    /** První den měsíce po měsíci `$month`. */
    public static function next(LocalDate $month): LocalDate
    {
        return $month->firstOfMonth()->plusDays(31)->firstOfMonth();
    }

    private static function monthOf(CompanyExport $export): LocalDate
    {
        return LocalDate::fromString($export->month ?? throw new LogicException('Balík pro účetní nemá měsíc.'));
    }

    /** Měsíc s rokem česky („říjen 2026“). */
    public static function spoken(LocalDate $month): string
    {
        $formatter = new IntlDateFormatter('cs_CZ', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, 'LLLL yyyy');
        $text = $formatter->format(new DateTimeImmutable((string) $month, new DateTimeZone('UTC')));

        return is_string($text) ? $text : throw new LogicException('Měsíc nejde napsat česky.');
    }
}
