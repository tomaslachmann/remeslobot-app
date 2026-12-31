<?php

namespace App\Domain\Exports\Kinds\AccountantPack;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\ExportKind;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\Messages\PackClaim;
use App\Domain\Exports\Messages\PackGaps;
use App\Domain\Exports\Messages\PackLink;
use App\Domain\Exports\Messages\UnsentMonths;
use App\Domain\Exports\MonthlyPack\MonthlyPackOffer;
use App\Domain\Exports\Parts\Documents\DocumentsPart;
use App\Domain\Files\Files;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Balík pro účetní za měsíc (CONTEXT: Balík pro účetní, #301): vystavené doklady s PDF a ISDOC a jejich tabulka
 * ({@see PackDocumentsPart}), tabulka nákladů s fotkami účtenek ({@see PackCostsPart}). Měsíc bez dokladů i nákladů
 * balík nemá, budoucí měsíc také ne; za běžící měsíc vznikne a oznámení, karta poslání i e-mail řeknou, že úplný není
 * ({@see PackClaim::$beforeMonthEnd}). Co v balíku chybí, říká {@see PackGaps}.
 */
final readonly class AccountantPack implements ExportKind
{
    public const string NAME = ExportKinds::ACCOUNTANT;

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
            throw new Rejection(self::FUTURE_MONTH, 'Balík pro účetní za '.PackClaim::spoken($first).' připravit nejde, ten měsíc ještě nezačal.');
        }
        if (! PackDocumentsPart::documents($first)->exists() && ! PackCostsPart::costs($first)->exists()) {
            throw new Rejection(self::EMPTY_MONTH, 'Za '.PackClaim::spoken($first).' nejsou žádné vystavené doklady ani náklady, balík pro účetní by byl prázdný.');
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

    /** Připravený balík čeká na poslání stejně dlouho, jako pak platí odkaz v e-mailu ({@see PackLink::VALID_DAYS}). */
    public function validUntil(CarbonImmutable $ready): CarbonImmutable
    {
        return $ready->addDays(PackLink::VALID_DAYS);
    }

    /**
     * Změnily se doklady nebo náklady balíku od chvíle, kdy se začal připravovat: něco přibylo nebo se opravilo, nebo to, co
     * nese, do něj už nepatří (zrušený náklad)? Část, která se nesložila, změna není, jinak by se balík sestavoval pořád
     * dokola. Volá se ve firmě exportu.
     */
    public function changed(CompanyExport $export): bool
    {
        $month = self::monthOf($export);
        $documents = PackDocumentsPart::documents($month);
        $costs = PackCostsPart::costs($month);

        return $documents->clone()->where('documents.issued_at', '>', $export->created_at)->exists()
            || $costs->clone()->where('costs.updated_at', '>', $export->created_at)->exists()
            || DB::table('company_export_items')->where('export_id', $export->id)
                ->whereNotIn('item_id', $documents->select('documents.id')->toBase())->whereNotIn('item_id', $costs->select('costs.id')->toBase())->exists();
    }

    public function unsentBefore(CompanyExport $export): array
    {
        $month = self::monthOf($export);
        $months = array_unique([...PackDocumentsPart::unsentMonths($month), ...PackCostsPart::unsentMonths($month)]);
        sort($months);

        return $months;
    }

    /** Za ním je vždycky otázka, komu ho poslat: když to jde, přijde místo oznámení karta ({@see MonthlyPackOffer}). */
    public function readyText(CompanyExport $export): string
    {
        $month = self::monthOf($export);
        [$early, $sentBefore, $unsent] = CompanyContext::run($export->company_id, fn (): array => [PackClaim::of($export)->beforeMonthEnd, SharePack::sentBefore($export), UnsentMonths::before($export)]);

        return 'Balík za '.PackClaim::spoken($month).' je připravený.'
            .($sentBefore ? ' '.PackClaim::SENT_BEFORE : '')
            .($early ? ' Měsíc ještě neskončil, je v něm jen to, co je zatím zapsané.' : '')
            .($export->missing > 0 ? ' Něco se do něj nedostalo, zeptej se mě co.' : '')
            .($unsent === null ? '' : ' '.$unsent);
    }

    public function failedText(CompanyExport $export): string
    {
        return 'Balík pro účetní za '.PackClaim::spoken(self::monthOf($export)).' se nepodařilo připravit. Zkus to prosím znovu.';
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
}
