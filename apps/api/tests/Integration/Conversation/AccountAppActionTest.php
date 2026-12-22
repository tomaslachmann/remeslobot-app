<?php

use App\Domain\AccessGrants\Actions\OfferAccess;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Ai\Reply;
use App\Domain\Documents\Document;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Commands\SendQuote\Card\QuoteSentCardPreview;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\AccessOffer\AccessOfferContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Quotes;

/*
 * Úkony v Účtu a u dokladů, které řemeslník dělá přímo v aplikaci, celou cestou (#2204, ADR 0049 zásada 10): požadavek
 * z telefonu → záznam `app_action` → fakta v historii dalšího tahu. Jádro záznamu testuje `AppActionEntryTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | přístup: udělit, „Teď ne“, odebrat | záznam a `access_grant_changed` s druhem a stavem |
 * | udělení, na které čeká karta nabídky | jen výsledek karty, žádný `app_action` |
 * | „Povolit“ na kartě, odebrání nástrojem Báry, odmítnutý požadavek | žádný další záznam |
 * | údaje firmy řečené ručně | `company_details_confirmed` se zdrojem, bez jména a IČO |
 * | podpis protokolu, odkaz do portálu | `handover_protocol_signed`, `portal_link_issued` |
 * | položky přepsané na kartě faktury a nabídky | `document_draft_revised`, `quote_edited`, bez názvů a částek |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    $this->travelTo('2026-12-12 15:00:00');
    Queue::fake();
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    TradesmanTurns::install();
    ['token' => $this->token, 'company' => $companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
    $this->scene = Appointments::scene($this->company, phone: '602333444', workerId: (string) $user->id);
    // Nový kurzor konzumenta začíná od teď: události přípravy ho nezajímají.
    Turns::drainEvents();
});

/** Požadavek z telefonu na cestu firmy. */
function accountRequest(mixed $test, string $method, string $path, array $body = []): mixed
{
    return $test->withToken($test->token)->json($method, "/api/companies/{$test->company->id}/{$path}", $body, IdempotencyKey::header());
}

/** @return list<string> druhy záznamů, které v rozhovoru zanechaly úkony (bez zpráv testu a odpovědí Báry) */
function accountKinds(mixed $test): array
{
    Turns::drainEvents();

    return array_values(array_filter(array_column(TradesmanTurns::entries($test->scene), 0), fn (string $kind) => in_array($kind, ['app_action', 'proposal_outcome'], true)));
}

/** @return list<array<string, mixed>> co o úkonech v aplikaci dostane model v dalším tahu; čas úkonu hlídá jádro */
function accountTold(mixed $test): array
{
    Turns::drainEvents();
    $model = TradesmanTurns::ask($test->scene, 'Co je nového?', [Reply::withText('Nic.')]);
    $told = [];
    $walk = function (mixed $node) use (&$walk, &$told): void {
        if (! is_array($node)) {
            return;
        }
        if (isset($node['tradesman_in_app'])) {
            expect($node['tradesman_in_app'])->toHaveKey('done_at');
            $told[] = array_diff_key($node['tradesman_in_app'], ['done_at' => true]);
        }
        array_map($walk, $node);
    };
    $walk(TradesmanTurns::subject($model->prompts()[0]->system)['conversation']);

    return $told;
}

/** Karta nabídky přístupu v rozhovoru řemeslníka, jak ji položí nástroj Báry. */
function accountOfferCard(mixed $test, string $access): string
{
    $company = $test->company->id;
    $user = $test->scene->workerId;
    app(Actions::class)->run(Actor::assistant($company), new OfferAccess($access, $user));

    return (string) app(DomainProposals::class)->raise(Actor::assistant($company), new RaiseProposal(
        type: QuestionType::NAME, subjectType: 'conversation', subjectId: $user, payload: AccessOfferContent::content($access, 'Termíny pak domluvím jen do volna.'),
        idempotencyKey: TurnKey::call((string) Str::uuid7(), 1, 0), groupKey: AccessOfferContent::groupKey($user, $access),
    ))->data['proposal_id'];
}

it('udělení, „Teď ne“ a odebrání přístupu v Účtu Bára dostane jako tři úkony', function () {
    accountRequest($this, 'PUT', 'access-grants/contacts/grant')->assertOk();
    accountRequest($this, 'PUT', 'access-grants/calendar/decline')->assertOk();
    accountRequest($this, 'DELETE', 'access-grants/contacts')->assertOk();

    expect(accountKinds($this))->toBe(['app_action', 'app_action', 'app_action'])
        ->and(accountTold($this))->toEqual([
            ['what' => 'access_grant_changed', 'access' => 'contacts', 'state' => 'granted'],
            ['what' => 'access_grant_changed', 'access' => 'calendar', 'state' => 'declined'],
            ['what' => 'access_grant_changed', 'access' => 'contacts', 'state' => 'revoked'],
        ]);
});

it('zapnutí, na které čeká karta nabídky, Bára dostane jen jako výsledek karty, ani při opakování požadavku', function () {
    accountOfferCard($this, 'calendar');
    $headers = IdempotencyKey::header();
    foreach (range(1, 2) as $ignored) {
        $this->withToken($this->token)->putJson("/api/companies/{$this->company->id}/access-grants/calendar/grant", [], $headers)->assertOk()->assertJsonPath('state', 'granted');
        Turns::drainEvents();
    }

    expect(accountKinds($this))->toBe(['proposal_outcome']);

    // Vyřízená karta už nečeká: další zapnutí po odebrání je zase úkon v aplikaci.
    accountRequest($this, 'DELETE', 'access-grants/calendar')->assertOk();
    accountRequest($this, 'PUT', 'access-grants/calendar/grant')->assertOk();

    expect(accountKinds($this))->toBe(['proposal_outcome', 'app_action', 'app_action']);
});

it('přístup povolený ťuknutím na kartě není úkon v aplikaci', function () {
    $card = accountOfferCard($this, 'calendar');
    accountRequest($this, 'POST', "proposals/{$card}/answer", ['answer' => ['option' => AccessOfferContent::ALLOW]])->assertOk();

    expect(accountKinds($this))->toBe(['proposal_outcome']);
});

it('odmítnutý požadavek ani odebrání nástrojem Báry další záznam nezaloží', function () {
    accountRequest($this, 'PUT', 'access-grants/contacts/grant')->assertOk();
    accountRequest($this, 'PUT', 'access-grants/contacts/decline')->assertUnprocessable();
    Turns::drainEvents();
    TradesmanTurns::ask($this->scene, 'Vypni mi kontakty.', [
        Reply::withToolCall('revoke_access', ['access' => 'contacts', 'said' => 'Vypni mi kontakty'], id: 'call_revoke'), Reply::withText('Vypnuto.'),
    ]);

    expect(accountRequest($this, 'GET', 'access-grants')->assertOk()->json('grants.*.state'))->toContain('revoked')
        ->and(accountKinds($this))->toBe(['app_action']);
});

it('údaje firmy uložené v aplikaci Bára dostane jako úkon bez jména a IČO', function () {
    $version = CompanyDetailsApi::version($this, $this->token, $this->company->id);
    accountRequest($this, 'PUT', 'details', ['name' => 'Jan Hájek', 'ico' => '27082440', 'vat_payer' => false, 'registry_entry' => null, 'version' => $version])->assertOk();

    expect(accountTold($this))->toEqual([['what' => 'company_details_confirmed', 'source' => 'manual']]);
});

it('podpis protokolu a odkaz do portálu Bára dostane jako dva úkony', function () {
    $job = $this->scene->jobId;
    $protocol = (string) CompanyActions::run($this->company, new DraftHandoverProtocol($job, new HandoverContent('Obklad koupelny.', null)), actor: $this->scene->tradesman())->data['protocol_id'];
    Turns::drainEvents();

    $this->withToken($this->token)->withHeaders(['Accept' => 'application/json', ...IdempotencyKey::header()])
        ->post("/api/companies/{$this->company->id}/handover-protocols/{$protocol}/signature", ['file' => UploadedFile::fake()->createWithContent('podpis.png', FileFixtures::png('podpis')), 'version' => 1])
        ->assertOk();
    accountRequest($this, 'POST', 'portal-links', ['record_id' => $protocol])->assertOk();

    expect(accountTold($this))->toEqual([
        ['what' => 'handover_protocol_signed', 'handover_protocol_id' => $protocol, 'job_id' => $job, 'has_reservations' => false],
        ['what' => 'portal_link_issued', 'job_id' => $job, 'person_id' => $this->scene->customerId],
    ]);
});

it('položky přepsané na kartě faktury Bára dostane jako úkon bez názvů a částek', function () {
    $draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $card = Proposals::approval($this->company, CreditNotes::room($this->company, $draft), ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($this->company, $draft)], text: null);
    $version = CompanyContext::run($this->company->id, fn (): int => Document::query()->findOrFail($draft)->version);
    Turns::drainEvents();

    accountRequest($this, 'PUT', "proposals/{$card}/lines", ['expected_version' => $version, 'lines' => [
        ['name' => 'baterie', 'quantity' => '2.000', 'unit' => 'piece', 'unit_price' => 150000, 'vat_code' => null],
    ]])->assertOk()->assertJsonPath('version', $version + 1);

    expect(accountTold($this))->toEqual([[
        'what' => 'document_draft_revised', 'document_id' => $draft, 'doc_type' => 'invoice',
        'changes' => [['line' => 1, 'change' => 'changed', 'fields' => ['unit_price']]],
    ]]);
});

it('položky přepsané na kartě nabídky Bára dostane jako úkon bez názvů a částek', function () {
    $quote = Quotes::create($this->company);
    $until = (string) $this->company->today()->plusDays(30);
    CompanyActions::run($this->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [$until, $quote]));
    $preview = CompanyContext::run($this->company->id, fn (): array => app(QuoteSentCardPreview::class)->of(Quote::query()->findOrFail($quote), 'sms'));
    $card = Proposals::approval($this->company, Proposals::room($this->company), ['type' => SendQuoteCommand::NAME, 'input' => ['quote_id' => $quote, 'expected_version' => 1, 'channel' => 'sms', 'preview' => ['unsent' => null, ...$preview]]], text: null);
    Turns::drainEvents();

    accountRequest($this, 'PUT', "proposals/{$card}/lines", ['expected_version' => 1, 'lines' => [
        ['name' => 'Pokládka vinylu', 'quantity' => '20.000', 'unit' => 'square_metre', 'unit_price' => 40000, 'vat_code' => null],
    ]])->assertOk();

    $told = accountTold($this);
    expect($told)->toHaveCount(1)
        ->and(array_keys($told[0]))->toBe(['what', 'quote_id', 'job_id', 'revision_no'])
        ->and([$told[0]['what'], $told[0]['quote_id']])->toBe(['quote_edited', $quote]);
});
