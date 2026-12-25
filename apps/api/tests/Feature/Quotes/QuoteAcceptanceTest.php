<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Přijetí nabídky (#274, část A; ADR 0006): zákazník přes odkaz přijme verzi, kterou viděl, a přijetí ukazuje
 * na ni. Starší verze je konflikt. Přijmout smí jen zákazník nebo kontaktní osoba zakázky přes svůj odkaz,
 * parťák ani řemeslník ne (rozhodnutí orchestrátora 22. 11. 2026).
 */

// Nabídka z `Quotes::content()` platí do 5. 12. 2026: bez pevného dne by přijetí po tomto datu končilo „Platnost nabídky uplynula“.
beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague')));

/** Odeslaná nabídka u nové zakázky; vrací firmu, nabídku, zakázku a jejího zákazníka. */
function acceptanceScene(): array
{
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();
    $job = Quotes::load($company, $id)->job_id;

    return [$company, $id, $job, Jobs::load($company, $job)->customer_person_id];
}

/** Aktér z platného odkazu zakázky pro člověka, se stropem zakázky odkazu. */
function acceptanceActor(Company $company, string $job, string $person): Actor
{
    $links = app(PortalLinks::class);
    $token = $links->issue(Rules::tradesman($company), $job, $person);

    return CompanyContext::run($company->id, fn () => $links->actor($links->open($token) ?? throw new LogicException('Odkaz neplatí.')));
}

function acceptanceRun(Actor $actor, AcceptQuote $action): Result
{
    return app(Actions::class)->run($actor, $action);
}

/** Pošle úpravu nabídky jako další verzi a vrátí ID nové odeslané verze. */
function acceptanceResend(Company $company, string $id, int $version): string
{
    expect(Quotes::run($company, new EditQuote($id, $version, Quotes::content('Jen obývák')))->ok())->toBeTrue()
        ->and(Quotes::run($company, SendQuote::direct($id, $version + 1))->ok())->toBeTrue();

    return Quotes::revision($company, $id)->id;
}

it('když zákazník přijme verzi 2, přijetí se váže na verzi 2 a čekání na zákazníka skončí', function () {
    [$company, $id, $job, $customer] = acceptanceScene();
    $second = acceptanceResend($company, $id, 2);

    $result = acceptanceRun(acceptanceActor($company, $job, $customer), new AcceptQuote($id, $second, 4));
    $quote = Quotes::load($company, $id);
    $events = CompanyActions::events($company, 'quote.accepted');

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data)->toMatchArray(['revision_id' => $second, 'revision_no' => 2, 'version' => 5])
        ->and($quote->state)->toBe(Quote::ACCEPTED)
        ->and($quote->accepted_revision_id)->toBe($second)
        ->and($quote->accepted_at)->not->toBeNull()
        ->and($events)->toHaveCount(1)
        ->and($events[0]['payload'])->toBe(['job_id' => $job, 'revision_id' => $second, 'revision_no' => 2])
        ->and(CompanyContext::run($company->id, fn () => SentQuotes::awaitingCustomer([$job])))->toBe([$job => null]);
});

it('přijetí starší verze, než jakou zákazník teď vidí, je konflikt a nic nezmění', function () {
    [$company, $id, $job, $customer] = acceptanceScene();
    $first = Quotes::revision($company, $id)->id;
    acceptanceResend($company, $id, 2);

    $result = acceptanceRun(acceptanceActor($company, $job, $customer), new AcceptQuote($id, $first));

    expect($result->outcome)->toBe(Outcome::Conflict)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT)
        ->and(Quotes::load($company, $id)->accepted_revision_id)->toBeNull()
        ->and(CompanyActions::events($company, 'quote.accepted'))->toBe([]);
});

it('verze jiné nabídky téže zakázky je konflikt a nic nezmění', function () {
    [$company, $id, $job, $customer] = acceptanceScene();
    $other = CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($other, 1))->ok())->toBeTrue();

    $result = acceptanceRun(acceptanceActor($company, $job, $customer), new AcceptQuote($id, Quotes::revision($company, $other)->id));

    expect($result->outcome)->toBe(Outcome::Conflict)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT)
        ->and(Quotes::load($company, $other)->state)->toBe(Quote::SENT)
        ->and(CompanyActions::events($company, 'quote.accepted'))->toBe([]);
});

it('po posledním dni platnosti v pásmu firmy se nabídka nepřijme, v poslední den ano', function (string $at, Outcome $outcome, string $state) {
    [$company, $id, $job, $customer] = acceptanceScene();
    $actor = acceptanceActor($company, $job, $customer);
    // Platnost je do 5. 12. 2026 (`Quotes::content`); 6. 12. 0:30 v Praze je v UTC ještě 5. 12.
    $this->travelTo(CarbonImmutable::parse($at, 'Europe/Prague'));

    $result = acceptanceRun($actor, new AcceptQuote($id, Quotes::revision($company, $id)->id));

    expect($result->outcome)->toBe($outcome)
        ->and($result->data['code'] ?? null)->toBe($outcome === Outcome::Ok ? null : AcceptQuote::NOT_AWAITING)
        ->and(Quotes::load($company, $id)->state)->toBe($state);
})->with([
    'den po platnosti, v UTC ještě poslední den' => ['2026-12-06 00:30', Outcome::Rejected, Quote::SENT],
    'poslední den platnosti večer' => ['2026-12-05 23:30', Outcome::Ok, Quote::ACCEPTED],
]);

// Zakladatel 25. 12. 2026: „Ne, kdykoli čeká jakákoli novější verze“ (dřív koncept přijetí nebránil, #274).
it('dokud čeká novější verze, odeslanou zákazník nepřijme a novou jde odeslat a přijmout', function () {
    [$company, $id, $job, $customer] = acceptanceScene();
    $sent = Quotes::revision($company, $id)->id;
    expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Rozpracovaná')))->ok())->toBeTrue();
    $actor = acceptanceActor($company, $job, $customer);

    expect(acceptanceRun($actor, new AcceptQuote($id, $sent, 2))->outcome)->toBe(Outcome::Conflict)
        ->and(acceptanceRun($actor, new AcceptQuote($id, $sent))->data['code'] ?? null)->toBe(AcceptQuote::NEWER_VERSION)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT)
        ->and(Quotes::run($company, SendQuote::direct($id, 3))->ok())->toBeTrue();
    $new = Quotes::revision($company, $id)->id;

    expect(acceptanceRun($actor, new AcceptQuote($id, $new))->outcome)->toBe(Outcome::Ok)
        ->and(Quotes::load($company, $id)->accepted_revision_id)->toBe($new)->not->toBe($sent);
});

it('kontaktní osoba zakázky přes svůj odkaz nabídku přijme', function () {
    [$company, $id, $job] = acceptanceScene();
    $contact = People::create($company, 'Petr Výbor', '+420777000222');
    Jobs::run($company, new AddJobContact($job, $contact));

    expect(acceptanceRun(acceptanceActor($company, $job, $contact), new AcceptQuote($id, Quotes::revision($company, $id)->id))->outcome)->toBe(Outcome::Ok);
});

it('odkaz jiné zakázky téhož zákazníka nabídku nepřijme', function () {
    [$company, $id, , $customer] = acceptanceScene();
    $other = Jobs::create($company, $customer, 'Terasa');

    $result = acceptanceRun(acceptanceActor($company, $other, $customer), new AcceptQuote($id, Quotes::revision($company, $id)->id));

    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe('outside_ceiling_scope')
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
});

it('člověk mimo zakázku nabídku nepřijme ani s odkazem pod stropem té zakázky', function () {
    [$company, $id, $job, $customer] = acceptanceScene();
    $stranger = People::create($company, 'Jan Cizí', '+420777000333');
    // Odkaz pro nezúčastněného `PortalLinks` nevydá; akce to hlídá sama (obrana do hloubky).
    $actor = Actor::customerLink($company->id, $stranger)->under(VerdictCeiling::gate(Verdict::Execute, $customer, false)->onJob($job));

    expect(fn () => acceptanceRun($actor, new AcceptQuote($id, Quotes::revision($company, $id)->id)))->toThrow(ModelNotFoundException::class)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
});

it('nikdo jiný než zákazník přes odkaz nabídku nepřijme', function (Closure $actor) {
    [$company, $id] = acceptanceScene();

    $result = acceptanceRun($actor($company), new AcceptQuote($id, Quotes::revision($company, $id)->id));

    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe(AcceptQuote::CUSTOMER_ONLY)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
})->with([
    'řemeslník' => [fn (Company $company) => Rules::tradesman($company)],
    'systém' => [fn (Company $company) => Actor::system($company->id)],
    'parťák za řemeslníka' => [fn (Company $company) => Actor::assistantFor($company->id, Proposals::tradesman($company))],
    'parťák v rozhovoru se zákazníkem' => [fn (Company $company) => Actor::assistant($company->id)],
]);

it('nabídku, která na přijetí nečeká, zákazník nepřijme', function (Closure $prepare) {
    [$company, $id, $job, $customer] = acceptanceScene();
    $prepare($company, $id);

    $result = acceptanceRun(acceptanceActor($company, $job, $customer), new AcceptQuote($id, Quotes::revision($company, $id)->id));

    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe(AcceptQuote::NOT_AWAITING);
})->with([
    'už přijatá' => [fn (Company $company, string $id) => Quotes::setState($company, $id, Quote::ACCEPTED)],
    'odmítnutá' => [fn (Company $company, string $id) => Quotes::setState($company, $id, Quote::DECLINED)],
    'prošlá' => [fn (Company $company, string $id) => Quotes::setState($company, $id, Quote::EXPIRED)],
]);

it('neodeslanou nabídku zákazník nepřijme', function () {
    [$company, , $job, $customer] = acceptanceScene();
    $draft = CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id'];

    $result = acceptanceRun(acceptanceActor($company, $job, $customer), new AcceptQuote($draft, Quotes::revision($company, $draft)->id));

    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe(AcceptQuote::NOT_AWAITING);
});

it('databáze drží přijatou verzi právě u schválené nabídky a jen verzi téže nabídky', function (Closure $sql) {
    [$company, $id, $job] = acceptanceScene();
    $other = CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    [$statement, $bindings] = $sql($id, Quotes::revision($company, $id)->id, Quotes::revision($company, $other)->id);

    expect(fn () => CompanyActions::run($company, new RunStatement($statement, $bindings)))->toThrow(QueryException::class);
})->with([
    'schválená bez verze' => [fn (string $id) => ["update quotes set state = 'accepted' where id = ?", [$id]]],
    'verze bez schválení' => [fn (string $id, string $revision) => ['update quotes set accepted_revision_id = ?, accepted_at = now() where id = ?', [$revision, $id]]],
    'schválení bez času' => [fn (string $id, string $revision) => ["update quotes set state = 'accepted', accepted_revision_id = ? where id = ?", [$revision, $id]]],
    'verze jiné nabídky' => [fn (string $id, string $revision, string $foreign) => ["update quotes set state = 'accepted', accepted_revision_id = ?, accepted_at = now() where id = ?", [$foreign, $id]]],
]);
