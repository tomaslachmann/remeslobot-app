<?php

namespace Tests\Support;

use App\Domain\Company\Company;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;

final class Quotes
{
    public static function content(string $name = 'Pokládka vinylu'): QuoteContent
    {
        return new QuoteContent([
            new QuoteLine($name, '20.000', Unit::SquareMetre, 35000, 'non_payer', null, 'said'),
        ], 'net', '2026-11-05', '2026-12-05');
    }

    public static function create(Company $company): string
    {
        $job = Jobs::create($company, People::create($company, 'Jan Novák', '777123456'));
        $result = CompanyActions::run($company, new CreateQuote($job, self::content()));

        return $result->data['quote_id'];
    }

    public static function load(Company $company, string $id): Quote
    {
        return CompanyContext::run($company->id, fn () => Quote::query()->findOrFail($id));
    }

    public static function revision(Company $company, string $id): QuoteRevision
    {
        return CompanyContext::run($company->id, fn () => self::load($company, $id)->latestRevision());
    }

    public static function lines(Company $company, string $id): array
    {
        return CompanyContext::run($company->id, fn () => self::revision($company, $id)->lines());
    }

    public static function fixture(array $input, string $origin = 'said'): QuoteContent
    {
        return new QuoteContent(array_map(fn (array $line) => new QuoteLine(
            $line['description'] ?? 'Práce', $line['quantity'], Unit::from($line['unit'] ?? 'hour'),
            $line['unit_price'], $line['vat_mode'], $line['vat_code'] ?? null, $origin,
        ), $input['lines']), $input['price_basis'], $input['taxable_date'], paymentMethod: PaymentMethod::from($input['payment_method']));
    }
}
