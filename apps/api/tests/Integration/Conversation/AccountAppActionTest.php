<?php

use App\Domain\AccessGrants\Actions\OfferAccess;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Ai\Reply;
use App\Domain\Conversation\Kinds\AppAction\AppActionKind;
use App\Domain\Documents\Document;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\AccessOffer\AccessOfferContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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

/*
 * Úkony v Účtu a u dokladů, které řemeslník dělá přímo v aplikaci, celou cestou (#2204, ADR 0049 zásada 10): požadavek
 * z telefonu → záznam `app_action` → fakta v historii dalšího tahu. Jádro záznamu testuje `AppActionEntryTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | přístup: udělit, „Teď ne“, odebrat | záznam a `access_granted` / `access_declined` / `access_revoked` s druhem |
 * | udělení, na které čeká karta nabídky | jen výsledek karty, žádný `app_action` |
 * | udělení, kartu mezitím vyřídilo druhé zařízení | jen výsledek karty, žádný `app_action` |
 * | udělení, čekající kartu vyřídit nejde (karta bez „Povolit“, cizí rozhovor) | jeden `access_granted`, karta čeká dál |
 * | „Povolit“ na kartě, odebrání nástrojem Báry, odmítnutý požadavek | žádný další záznam |
 * | údaje firmy řečené ručně | `company_details_confirmed` se zdrojem, bez jména a IČO |
 * | podpis protokolu, odkaz do portálu | `handover_protocol_signed` (podepsal zákazník), `portal_link_issued` |
 * | položky přepsané na kartě | žádný `app_action`: Bára to ví z výsledku karty (`edited_on_card`, #2055) |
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

/** @return list<array<string, mixed>> co o úkonech v aplikaci dostane model v dalším tahu; pole jádra (kdo a kdy) tu jen jsou, hlídá je `AppActionEntryTest` */
function accountTold(mixed $test): array
{
    Turns::drainEvents();
    $model = TradesmanTurns::ask($test->scene, 'Co je nového?', [Reply::withText('Nic.')]);
    $told = [];
    $walk = function (mixed $node) use (&$walk, &$told): void {
        if (! is_array($node)) {
            return;
        }
        if (isset($node[AppActionKind::FACTS])) {
            expect($node[AppActionKind::FACTS])->toHaveKey(AppActionKind::DONE_AT)->toHaveKey(AppActionKind::DONE_BY, AppActionKind::DONE_BY_TRADESMAN);
            $told[] = array_diff_key($node[AppActionKind::FACTS], [AppActionKind::DONE_AT => true, AppActionKind::DONE_BY => true]);
        }
        array_map($walk, $node);
    };
    $walk(TradesmanTurns::subject($model->prompts()[0]->system)['conversation']);

    return $told;
}

/** Karta nabídky přístupu řemeslníkovi, jak ji položí nástroj Báry; `$conversation` = člen, v jehož rozhovoru je (výchozí on sám). */
function accountOfferCard(mixed $test, string $access, ?string $conversation = null): string
{
    $company = $test->company->id;
    $user = $test->scene->workerId;
    app(Actions::class)->run(Actor::assistant($company), new OfferAccess($access, $user));

    return (string) app(DomainProposals::class)->raise(Actor::assistant($company), new RaiseProposal(
        type: QuestionType::NAME, subjectType: 'conversation', subjectId: $conversation ?? $user, payload: AccessOfferContent::content($access, 'Termíny pak domluvím jen do volna.'),
        idempotencyKey: TurnKey::call((string) Str::uuid7(), 1, 0), groupKey: AccessOfferContent::groupKey($user, $access),
    ))->data['proposal_id'];
}

it('udělení, „Teď ne“ a odebrání přístupu v Účtu Bára dostane jako tři úkony', function () {
    accountRequest($this, 'PUT', 'access-grants/contacts/grant')->assertOk();
    accountRequest($this, 'PUT', 'access-grants/calendar/decline')->assertOk();
    accountRequest($this, 'DELETE', 'access-grants/contacts')->assertOk();

    expect(accountKinds($this))->toBe(['app_action', 'app_action', 'app_action'])
        ->and(accountTold($this))->toEqual([
            ['action' => 'access_granted', 'access' => 'contacts'],
            ['action' => 'access_declined', 'access' => 'calendar'],
            ['action' => 'access_revoked', 'access' => 'contacts'],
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

it('zapnutí, při kterém kartu mezitím vyřídilo druhé zařízení, Bára dostane jen jako výsledek karty', function () {
    $card = accountOfferCard($this, 'calendar');
    $tapped = false;
    // Ťuknutí na „Povolit“ přijde ve chvíli, kdy server čekající kartu už našel, ale ještě na ni neodpověděl.
    DB::listen(function (QueryExecuted $query) use (&$tapped, $card) {
        if (! $tapped && str_contains($query->sql, '"group_key" = ')) {
            $tapped = true;
            expect(Proposals::answer($this->company, $this->scene->workerId, $card, ['option' => AccessOfferContent::ALLOW])->ok())->toBeTrue();
        }
    });

    accountRequest($this, 'PUT', 'access-grants/calendar/grant')->assertOk()->assertJsonPath('state', 'granted');

    expect($tapped)->toBeTrue()
        ->and(accountKinds($this))->toBe(['proposal_outcome']);
});

it('zapnutí přístupu, který čekající karta povolit neumí, je úkon v aplikaci', function () {
    $card = accountOfferCard($this, 'call_forwarding');

    accountRequest($this, 'PUT', 'access-grants/call_forwarding/grant')->assertOk()->assertJsonPath('state', 'granted');

    expect(accountKinds($this))->toBe(['app_action'])
        ->and(accountTold($this))->toEqual([['action' => 'access_granted', 'access' => 'call_forwarding']])
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending);
});

it('zapnutí, při kterém se kartu vyřídit nepovede, je úkon v aplikaci', function () {
    $colleague = Companies::user();
    Companies::addMember($this->company, $colleague);
    // Karta s klíčem skupiny tohoto člena, ale v rozhovoru kolegy: odpovědět na ni nesmí.
    accountOfferCard($this, 'calendar', $colleague->id);

    accountRequest($this, 'PUT', 'access-grants/calendar/grant')->assertOk()->assertJsonPath('state', 'granted');

    expect(accountKinds($this))->toBe(['app_action'])
        ->and(accountTold($this))->toEqual([['action' => 'access_granted', 'access' => 'calendar']]);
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

    expect(accountTold($this))->toEqual([['action' => 'company_details_confirmed', 'source' => 'manual']]);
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
        ['action' => 'handover_protocol_signed', 'protocol_id' => $protocol, 'signed_by' => 'customer', 'job_id' => $job, 'has_reservations' => false],
        ['action' => 'portal_link_issued', 'job_id' => $job, 'person_id' => $this->scene->customerId],
    ]);
});

it('položky přepsané na kartě Bára zná z výsledku karty (#2055), podruhé se jako úkon nehlásí', function () {
    $draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $card = Proposals::approval($this->company, CreditNotes::room($this->company, $draft), ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($this->company, $draft)], text: null);
    $version = CompanyContext::run($this->company->id, fn (): int => Document::query()->findOrFail($draft)->version);
    Turns::drainEvents();

    accountRequest($this, 'PUT', "proposals/{$card}/lines", ['expected_version' => $version, 'lines' => [
        ['name' => 'baterie', 'quantity' => '2.000', 'unit' => 'piece', 'unit_price' => 150000, 'vat_code' => null],
    ]])->assertOk()->assertJsonPath('version', $version + 1);
    Turns::drainEvents();

    $model = TradesmanTurns::ask($this->scene, 'Co je nového?', [Reply::withText('Nic.')]);

    expect(json_encode(TradesmanTurns::subject($model->prompts()[0]->system)['conversation']))->toContain('edited_on_card')
        ->and(accountKinds($this))->not->toContain('app_action');
});
