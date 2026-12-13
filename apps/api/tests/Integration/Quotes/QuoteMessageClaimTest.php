<?php

use App\Domain\Company\Company;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Totals\VatNote;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Quote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\Timezone;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;

uses(CleanDatabase::class);

/*
 * Tvrzení zprávy o nabídce ze skutečného snímku verze (#1994): částka k úhradě a věta o dani, jak je spočítaly součty.
 *
 * | Verze | Částka | Věta o dani |
 * |---|---|---|
 * | neplátce | 7 000 Kč | bez věty |
 * | plátce | 8 470 Kč | „s DPH“ |
 * | přenesená daňová povinnost (§ 92e) | 7 000 Kč | „bez DPH“ |
 * | hotově s haléři | 7 007 Kč po zaokrouhlení | bez věty |
 * | daň zčásti v částce, zčásti ji odvede zákazník | žádná | žádná: částka se neřekne |
 * | druhá verze s jinou částkou | částka druhé verze, první ji zůstane | |
 */

function quoteClaimOf(string $vatMode, ?string $vatCode = null, int $unitPrice = 35000, PaymentMethod $paymentMethod = PaymentMethod::Cashless): QuoteMessageClaim
{
    $company = Companies::create('Hájek');
    $content = new QuoteContent([new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, $unitPrice, $vatMode, $vatCode, 'said')], 'net', '2026-11-05', '2026-12-05', paymentMethod: $paymentMethod);
    CompanyActions::run($company, new CreateQuote(Jobs::create($company, People::create($company, 'Jan Novák', '777123456')), $content));

    return quoteClaimOfLatest($company);
}

function quoteClaimOfLatest(Company $company): QuoteMessageClaim
{
    $id = (string) CompanyContext::run($company->id, fn () => Quote::query()->latest('id')->firstOrFail()->id);

    return QuoteMessageClaim::ofRevision(Quotes::revision($company, $id), Timezone::fromName('Europe/Prague'));
}

it('řekne částku a větu o dani podle součtů verze', function (string $vatMode, ?string $vatCode, int $payable, VatNote $tax, int $price = 35000, PaymentMethod $method = PaymentMethod::Cashless) {
    $claim = quoteClaimOf($vatMode, $vatCode, $price, $method);

    expect([$claim->payable, $claim->tax])->toBe([$payable, $tax]);
})->with([
    'neplátce' => ['non_payer', null, 700000, VatNote::NoVat],
    'plátce: s DPH' => ['standard', 'standard', 847000, VatNote::WithVat],
    'přenesená daňová povinnost: bez DPH' => ['reverse_charge_92e', null, 700000, VatNote::WithoutVat],
    'hotově s haléři: po zaokrouhlení' => ['non_payer', null, 700700, VatNote::NoVat, 35033, PaymentMethod::Cash],
]);

it('smíšenou daň neříká: částka se v tvrzení neobjeví', function () {
    $company = Companies::create('Hájek');
    $content = new QuoteContent([
        new QuoteLine('Materiál', '1.000', Unit::Piece, 100000, 'standard', 'standard', 'said'),
        new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'reverse_charge_92e', null, 'said'),
    ], 'net', '2026-11-05', '2026-12-05');
    CompanyActions::run($company, new CreateQuote(Jobs::create($company, People::create($company, 'Jan Novák', '777123456')), $content));

    $claim = quoteClaimOfLatest($company);

    expect([$claim->payable, $claim->tax])->toBe([null, null]);
});

it('druhá verze nabídky nese svou částku, první zůstává', function () {
    $company = Companies::create('Hájek');
    $quote = Quotes::create($company);
    $first = Quotes::revision($company, $quote);
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $content = new QuoteContent([new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 40000, 'non_payer', null, 'said')], 'net', '2026-11-05', '2026-12-05');
    expect(Quotes::run($company, new EditQuote($quote, 2, $content))->ok())->toBeTrue();

    $zone = Timezone::fromName('Europe/Prague');

    expect(QuoteMessageClaim::ofRevision(Quotes::revision($company, $quote), $zone)->payable)->toBe(800000)
        ->and(QuoteMessageClaim::ofRevision($first, $zone)->payable)->toBe(700000);
});
