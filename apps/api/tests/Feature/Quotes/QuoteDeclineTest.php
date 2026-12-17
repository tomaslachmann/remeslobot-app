<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\QuoteClaim;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Page\PortalQuote;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\CustomerAnswer\CustomerAnswer;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Odmítnutí nabídky zákazníkem (#1542): zákazník přes odkaz odmítne verzi, kterou viděl, s nepovinným důvodem.
 * Brána je stejná jako u přijetí (`CustomerAnswer`). Odmítnutou verzi nejde přijmout, řemeslník pošle novou.
 * Staženou nabídku (#1541) zákazník nepřijme ani neodmítne a čtení stavu (portál, tvrzení o nabídce, čekání na
 * zákazníka) ji ani odmítnutou nebere jako nabídku k přijetí.
 */

// Nabídka z `Quotes::content()` platí do 5. 12. 2026.
beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague')));

/** Odeslaná nabídka u nové zakázky a aktér z odkazu jejího zákazníka; vrací firmu, nabídku, zakázku a aktéra. */
function quoteDeclineScene(): array
{
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();
    $job = Quotes::load($company, $id)->job_id;
    $links = app(PortalLinks::class);
    $token = $links->issue(Rules::tradesman($company), $job, Jobs::load($company, $job)->customer_person_id);
    $actor = CompanyContext::run($company->id, fn () => $links->actor($links->open($token) ?? throw new LogicException('Odkaz neplatí.')));

    return [$company, $id, $job, $actor];
}

function quoteDeclineRun(Actor $actor, AcceptQuote|DeclineQuote $action): Result
{
    return app(Actions::class)->run($actor, $action);
}

function quoteDeclineSeen(Company $company, string $id): string
{
    return CompanyContext::run($company->id, fn () => SentQuotes::latest($id)?->id ?? throw new LogicException('Nabídka neodešla.'));
}

it('zákazník odmítne odeslanou verzi s důvodem: nabídka je odmítnutá a na zákazníka už nečeká', function () {
    [$company, $id, $job, $actor] = quoteDeclineScene();
    $seen = quoteDeclineSeen($company, $id);

    $result = quoteDeclineRun($actor, new DeclineQuote($id, $seen, '  Je to na nás moc drahé.  ', 2));
    $quote = Quotes::load($company, $id);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data)->toMatchArray(['revision_id' => $seen, 'revision_no' => 1, 'version' => 3])
        ->and($quote->state)->toBe(Quote::DECLINED)
        ->and($quote->decline_reason)->toBe('Je to na nás moc drahé.')
        ->and(CompanyActions::events($company, 'quote.declined'))->toHaveCount(1)
        ->and(CompanyActions::events($company, 'quote.declined')[0]['payload'])->toBe(['job_id' => $job, 'revision_id' => $seen, 'revision_no' => 1])
        ->and(CompanyContext::run($company->id, fn () => SentQuotes::awaitingCustomer([$job])))->toBe([$job => null]);
});

it('důvod je nepovinný: prázdný se neuloží, příliš dlouhý odmítnutí neprovede', function (?string $reason, Outcome $outcome, string $state) {
    [$company, $id, , $actor] = quoteDeclineScene();

    $result = quoteDeclineRun($actor, new DeclineQuote($id, quoteDeclineSeen($company, $id), $reason));

    expect($result->outcome)->toBe($outcome)
        ->and($result->data['code'] ?? null)->toBe($outcome === Outcome::Ok ? null : DeclineQuote::REASON_TOO_LONG)
        ->and(Quotes::load($company, $id)->state)->toBe($state)
        ->and(Quotes::load($company, $id)->decline_reason)->toBeNull();
})->with([
    'bez důvodu' => [null, Outcome::Ok, Quote::DECLINED],
    'jen mezery' => ['   ', Outcome::Ok, Quote::DECLINED],
    'přes mez' => [str_repeat('á', DeclineQuote::REASON_LIMIT + 1), Outcome::Rejected, Quote::SENT],
]);

it('odmítnutou verzi zákazník nepřijme ani znovu neodmítne', function (Closure $action) {
    [$company, $id, , $actor] = quoteDeclineScene();
    $seen = quoteDeclineSeen($company, $id);
    expect(quoteDeclineRun($actor, new DeclineQuote($id, $seen))->ok())->toBeTrue();

    $result = quoteDeclineRun($actor, $action($id, $seen));

    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe(CustomerAnswer::NOT_AWAITING)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::DECLINED);
})->with([
    'přijetí' => [fn (string $id, string $seen) => new AcceptQuote($id, $seen)],
    'odmítnutí' => [fn (string $id, string $seen) => new DeclineQuote($id, $seen)],
]);

it('po odmítnutí řemeslník upraví a pošle novou verzi, důvod zmizí a zákazník ji přijme', function () {
    [$company, $id, , $actor] = quoteDeclineScene();
    expect(quoteDeclineRun($actor, new DeclineQuote($id, quoteDeclineSeen($company, $id), 'Drahé'))->ok())->toBeTrue()
        ->and(Quotes::run($company, new EditQuote($id, 3, Quotes::content('Jen obývák')))->ok())->toBeTrue()
        ->and(Quotes::run($company, SendQuote::direct($id, 4))->ok())->toBeTrue()
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT)
        ->and(Quotes::load($company, $id)->decline_reason)->toBeNull();

    $result = quoteDeclineRun($actor, new AcceptQuote($id, quoteDeclineSeen($company, $id)));

    expect($result->outcome)->toBe(Outcome::Ok)->and($result->data['revision_no'])->toBe(2);
});

it('odmítnutí starší verze, než jakou zákazník teď vidí, je konflikt a nic nezmění', function () {
    [$company, $id, , $actor] = quoteDeclineScene();
    $first = quoteDeclineSeen($company, $id);
    expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Jen obývák')))->ok())->toBeTrue()
        ->and(Quotes::run($company, SendQuote::direct($id, 3))->ok())->toBeTrue();

    expect(quoteDeclineRun($actor, new DeclineQuote($id, $first))->outcome)->toBe(Outcome::Conflict)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT)
        ->and(CompanyActions::events($company, 'quote.declined'))->toBe([]);
});

it('po posledním dni platnosti zákazník nabídku neodmítne, nic na něj nečeká', function () {
    [$company, $id, , $actor] = quoteDeclineScene();
    $this->travelTo(CarbonImmutable::parse('2026-12-06 00:30', 'Europe/Prague'));

    $result = quoteDeclineRun($actor, new DeclineQuote($id, quoteDeclineSeen($company, $id)));

    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe(CustomerAnswer::NOT_AWAITING)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
});

it('nikdo jiný než zákazník přes odkaz nabídku neodmítne', function (Closure $actor) {
    [$company, $id] = quoteDeclineScene();

    $result = quoteDeclineRun($actor($company), new DeclineQuote($id, quoteDeclineSeen($company, $id)));

    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe(CustomerAnswer::CUSTOMER_ONLY)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
})->with([
    'řemeslník' => [fn (Company $company) => Rules::tradesman($company)],
    'systém' => [fn (Company $company) => Actor::system($company->id)],
]);

it('staženou nabídku zákazník nepřijme ani neodmítne, s vlastním kódem', function (Closure $action) {
    [$company, $id, , $actor] = quoteDeclineScene();
    $seen = quoteDeclineSeen($company, $id);
    expect(Quotes::run($company, new WithdrawQuote($id, 2))->ok())->toBeTrue();

    $result = quoteDeclineRun($actor, $action($id, $seen));

    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe(CustomerAnswer::WITHDRAWN)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::WITHDRAWN);
})->with([
    'přijetí' => [fn (string $id, string $seen) => new AcceptQuote($id, $seen)],
    'odmítnutí' => [fn (string $id, string $seen) => new DeclineQuote($id, $seen)],
]);

it('stažená ani odmítnutá nabídka se ve čtení stavu nechová jako nabídka k přijetí', function (Closure $close, string $shown) {
    [$company, $id, $job, $actor] = quoteDeclineScene();
    $close($company, $id, $actor);

    [$portal, $standing] = CompanyContext::run($company->id, function () use ($id) {
        $quote = Quote::query()->findOrFail($id);
        $revision = SentQuotes::latest($id) ?? throw new LogicException('Nabídka neodešla.');

        return [PortalQuote::of($quote, $revision, $revision->lines(), LocalDate::fromString('2026-11-20')), QuoteClaim::standingRevision($quote)];
    });

    expect($portal->state)->toBe($shown)
        ->and($portal->acceptKey)->toBeNull()
        ->and($portal->declineKey)->toBeNull()
        ->and($standing)->toBeNull()
        ->and(CompanyContext::run($company->id, fn () => SentQuotes::awaitingCustomer([$job])))->toBe([$job => null]);
})->with([
    'stažená' => [fn (Company $company, string $id) => expect(Quotes::run($company, new WithdrawQuote($id, 2))->ok())->toBeTrue(), 'closed'],
    'odmítnutá' => [fn (Company $company, string $id, Actor $actor) => expect(quoteDeclineRun($actor, new DeclineQuote($id, quoteDeclineSeen($company, $id)))->ok())->toBeTrue(), 'declined'],
]);

it('databáze drží důvod jen u odmítnuté nabídky a jen neprázdný', function (string $statement) {
    [$company, $id] = quoteDeclineScene();

    expect(fn () => CompanyActions::run($company, new RunStatement($statement, [$id])))->toThrow(QueryException::class);
})->with([
    'důvod u odeslané' => ["update quotes set decline_reason = 'Drahé' where id = ?"],
    'prázdný důvod' => ["update quotes set state = 'declined', decline_reason = '  ' where id = ?"],
    'stav mimo výčet' => ["update quotes set state = 'cancelled' where id = ?"],
]);
