<?php

namespace Tests\Support;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Proposals\AcceptSignatures;

/**
 * Harness pro testy nabídky. Odeslání chce podpis zařízení; tady je falešný ({@see AcceptSignatures}), platný
 * je jen {@see self::SIGNED}. Skutečný klíč má `QuoteSendingTest`.
 */
final class Quotes
{
    public const string SIGNED = 'valid';

    /** Akce nabídky za systém firmy s podpisem `$signature`; akce bez podpisu ho nečtou. */
    public static function run(Company $company, Action $action, ?string $key = null, ?string $signature = self::SIGNED): Result
    {
        app()->bind(SignatureVerifier::class, AcceptSignatures::class);

        return app(Actions::class)->run(Actor::system($company->id), $action, $key, $signature);
    }

    public static function content(string $name = 'Pokládka vinylu'): QuoteContent
    {
        return new QuoteContent([
            new QuoteLine($name, '20.000', Unit::SquareMetre, 35000, 'non_payer', null, 'said'),
        ], 'net', '2026-11-05', '2026-12-05');
    }

    /** Koncept u nové zakázky nového zákazníka; druhá nabídka ve firmě potřebuje jiný telefon. */
    public static function create(Company $company, string $phone = '777123456'): string
    {
        $job = Jobs::create($company, People::create($company, 'Jan Novák', $phone));
        $result = CompanyActions::run($company, new CreateQuote($job, self::content()));

        return $result->data['quote_id'];
    }

    /**
     * Stav nabídky přímo v databázi, bez akce. Schválená váže poslední odeslanou verzi jako přijetí
     * (`quotes_acceptance_check`); skutečné přijetí zákazníkem testuje `QuoteAcceptanceTest`.
     */
    public static function setState(Company $company, string $id, string $state): void
    {
        CompanyActions::run($company, new RunStatement(<<<'SQL'
            update quotes set state = ?,
                accepted_revision_id = case when ? = 'accepted' then (select r.id from quote_revisions r
                    where r.company_id = quotes.company_id and r.quote_id = quotes.id and r.sent_at is not null
                    order by r.revision_no desc limit 1) end,
                accepted_at = case when ? = 'accepted' then now() end
            where id = ?
            SQL, [$state, $state, $state, $id]));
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
