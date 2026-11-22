<?php

namespace Tests\Support\Documents;

use App\Domain\Company\Company;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Actions\TakeDocumentNumber;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use UnexpectedValueException;

/**
 * Harness pro testy dokladů. Vystavení tu jen vezme číslo z řady a zapíše ho k dokladu ({@see self::issue()});
 * snapshot a pečeť přidá skutečná akce vystavení (#48 části B a C).
 */
final class DocumentDrafts
{
    /** Zakázka nového zákazníka; další zakázka ve firmě potřebuje jiný telefon. */
    public static function job(Company $company, string $phone = '777123456'): string
    {
        return Jobs::create($company, People::create($company, 'Jan Novák', $phone));
    }

    /** Koncept typu `$type` u zakázky `$job`, bez ní u nové zakázky. */
    public static function create(Company $company, string $type = InvoiceType::NAME, ?string $job = null, ?string $original = null): string
    {
        $result = CompanyActions::run($company, new CreateDocumentDraft($job ?? self::job($company), $type, $original));

        return CompanyActions::string($result->data['document_id'] ?? null, 'Akce nevrátila ID dokladu: '.$result->reason);
    }

    public static function load(Company $company, string $id): Document
    {
        return CompanyContext::run($company->id, fn () => Document::query()->findOrFail($id));
    }

    /** Vezme další číslo z řady typu `$type` a roku `$year`, jako by doklad vystavil. */
    public static function take(Company $company, string $type = InvoiceType::NAME, int $year = 2026): int
    {
        return self::taken($company, $type, $year)['number'];
    }

    /** Vezme číslo z řady typu dokladu a zapíše ho k dokladu jako vystavení; vrátí číslo. */
    public static function issue(Company $company, string $id, int $year = 2026): int
    {
        $taken = self::taken($company, self::load($company, $id)->doc_type, $year);
        CompanyActions::run($company, new RunStatement(
            "update documents set state = 'issued', series_id = ?, number = ?, issued_at = now() where id = ?",
            [$taken['series_id'], $taken['number'], $id],
        ));

        return $taken['number'];
    }

    /**
     * Řada a číslo, které vystavení dostalo.
     *
     * @return array{series_id: string, number: int}
     */
    public static function taken(Company $company, string $type = InvoiceType::NAME, int $year = 2026): array
    {
        $result = CompanyActions::run($company, new TakeDocumentNumber($type, $year));
        if (! $result->ok()) {
            throw new UnexpectedValueException("Číslo z řady {$type} nevzniklo: {$result->reason}");
        }
        /** @var array{series_id: string, number: int} $taken */
        $taken = $result->data;

        return $taken;
    }

    /** Položka dokladu zapsaná přímo do tabulky; zápis položek akcí přidá #48 část B. */
    public static function addLine(Company $company, string $id, int $position = 1): void
    {
        CompanyActions::run($company, new RunStatement(
            "insert into document_lines (id, company_id, document_id, position, name, quantity, unit, unit_price, currency, vat_mode, vat_rate_bp, origin) values (gen_random_uuid(), ?, ?, ?, 'Pokládka vinylu', 20, 'square_metre', 35000, 'CZK', 'non_payer', 0, 'said')",
            [$company->id, $id, $position],
        ));
    }

    /** Vystavený doklad s položkou: firma má řádek ve všech tabulkách dokladů. */
    public static function issuedWithLine(Company $company): string
    {
        $id = self::create($company);
        self::addLine($company, $id);
        self::issue($company, $id);

        return $id;
    }

    /** Řádky tabulky dokladů ve firmě. */
    public static function count(Company $company, string $table = 'documents'): int
    {
        return CompanyActions::count($company, $table);
    }
}
