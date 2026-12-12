<?php

use App\Domain\Actions\Outcome;
use App\Domain\Quotes\Actions\DeleteQuoteDraft;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Quotes;

/*
 * Stažení odeslané nabídky řemeslníkem (#1541) a smazání nabídky, která nikdy neodešla. Stáhnout jde jen nabídku,
 * která čeká na zákazníka, přijatou ne; staženou jde upravit a poslat znovu. Smazat jde jen koncept, odeslanou ne.
 * Že staženou zákazník nepřijme, testuje `QuoteDeclineTest`.
 */

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague')));

it('řemeslník stáhne odeslanou nabídku; událost nese odeslanou verzi, ne koncept nad ní', function () {
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();
    $sent = Quotes::revision($company, $id)->id;
    expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Rozpracovaná')))->ok())->toBeTrue();

    $result = Quotes::run($company, new WithdrawQuote($id, 3));
    $events = CompanyActions::events($company, 'quote.withdrawn');

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data)->toMatchArray(['revision_id' => $sent, 'revision_no' => 1, 'version' => 4])
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::WITHDRAWN)
        ->and($events)->toHaveCount(1)
        ->and($events[0]['payload']['revision_id'])->toBe($sent);
});

it('nabídku, která na zákazníka nečeká, stáhnout nejde: přijatou ani koncept, odmítnutou ani staženou', function (?string $state, string $code) {
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    if ($state !== null) {
        expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();
        Quotes::setState($company, $id, $state);
    }
    $version = Quotes::load($company, $id)->version;

    $result = Quotes::run($company, new WithdrawQuote($id, $version));

    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe($code)
        ->and(Quotes::load($company, $id)->state)->toBe($state ?? Quote::DRAFT)
        ->and(CompanyActions::events($company, 'quote.withdrawn'))->toBe([]);
})->with([
    'přijatá' => [Quote::ACCEPTED, 'quote_closed'],
    'jen koncept' => [null, WithdrawQuote::NOT_SENT],
    'odmítnutá' => [Quote::DECLINED, WithdrawQuote::NOT_SENT],
    'už stažená' => [Quote::WITHDRAWN, WithdrawQuote::NOT_SENT],
]);

it('stažení se zastaralou verzí agregátu je konflikt; nabídku po platnosti stáhnout jde', function () {
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Europe/Prague'));

    expect(Quotes::run($company, new WithdrawQuote($id, 1))->outcome)->toBe(Outcome::Conflict)
        ->and(Quotes::run($company, new WithdrawQuote($id, 2))->outcome)->toBe(Outcome::Ok);
});

it('staženou nabídku řemeslník upraví a pošle znovu, zákazník ji pak zase vidí jako čekající', function () {
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue()
        ->and(Quotes::run($company, new WithdrawQuote($id, 2))->ok())->toBeTrue()
        ->and(Quotes::run($company, new EditQuote($id, 3, Quotes::content('Jen obývák')))->ok())->toBeTrue()
        ->and(Quotes::run($company, SendQuote::direct($id, 4))->ok())->toBeTrue();
    $job = Quotes::load($company, $id)->job_id;

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT)
        ->and(CompanyContext::run($company->id, fn () => SentQuotes::awaitingCustomer([$job])[$job]))->not->toBeNull();
});

it('koncept nabídky, která nikdy neodešla, se smaže i s verzí a položkami', function () {
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    $draft = Quotes::revision($company, $id)->id;

    $result = Quotes::run($company, new DeleteQuoteDraft($id, 1));
    $left = CompanyContext::run($company->id, fn () => [
        DB::table('quotes')->where('id', $id)->count(),
        DB::table('quote_revisions')->where('quote_id', $id)->count(),
        DB::table('quote_lines')->where('revision_id', $draft)->count(),
    ]);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($left)->toBe([0, 0, 0])
        ->and(CompanyActions::events($company, 'quote.draft_deleted'))->toHaveCount(1)
        ->and(CompanyActions::events($company, 'quote.draft_deleted')[0]['aggregate_id'])->toBe($id);
});

it('odeslanou nabídku smazat nejde, ani s konceptem nad ní; zastaralá verze je konflikt', function () {
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    $other = Quotes::create($company, '777123457');
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue()
        ->and(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Rozpracovaná')))->ok())->toBeTrue();

    $sent = Quotes::run($company, new DeleteQuoteDraft($id, 3));

    expect($sent->outcome)->toBe(Outcome::Rejected)->and($sent->data['code'])->toBe(DeleteQuoteDraft::NOT_DRAFT)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT)
        ->and(Quotes::run($company, new DeleteQuoteDraft($other, 2))->outcome)->toBe(Outcome::Conflict)
        ->and(Quotes::load($company, $other)->state)->toBe(Quote::DRAFT)
        ->and(CompanyActions::events($company, 'quote.draft_deleted'))->toBe([]);
});
