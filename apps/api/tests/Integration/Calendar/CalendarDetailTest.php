<?php

use App\Domain\Actions\Actor;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Files\Files;
use App\Domain\Files\ScanStatus;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\ApiContract;
use Tests\Support\AppProcess;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rooms;

// Soubor fotky vzniká mimo transakci (`Files::store`), proto bez obalující transakce Feature testů.
uses(CleanDatabase::class);

const APPOINTMENT_DETAIL = '/companies/{company}/calendar/appointments/{appointment}';
const WINDOW_DETAIL = '/companies/{company}/calendar/window';
const WINDOW_BUSY_TIME = '/companies/{company}/calendar/window/busy-time';

beforeEach(function () {
    FileFixtures::bindRetention();
    $this->travelTo(Appointments::at('2026-11-09 09:00'));
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->scene = Appointments::scene(Companies::find($this->company), workerId: $user->id);
    $this->base = "/api/companies/{$this->company}/calendar";
    $this->slot = Appointments::slot('2026-11-12 10:00');
    $this->window = fn (string $from = '2026-11-12T08:00:00+01:00', string $to = '2026-11-12T16:00:00+01:00') => $this->base.'/window?'.http_build_query(['starts_at' => $from, 'ends_at' => $to]);
    $this->detail = fn (string $id, ?string $token = null) => $this->withToken($token ?? $this->token)->getJson("{$this->base}/appointments/{$id}");
    $this->photo = function (string $jobId, bool $clean = true): string {
        $company = $this->scene->company->id;
        $file = app(Files::class)->storeIncoming(Actor::system($company), FileFixtures::stream(FileFixtures::png(Str::random())), 'job', $jobId, 'communication');
        if ($clean) {
            app(Files::class)->recordScan(Actor::system($company), $file, ScanStatus::Clean);
        }

        return $file;
    };
});

it('domluvený termín: adresa, zákazník s kontakty, poznámky, materiál a nabídka zakázky; čtení nic nezmění', function () {
    $s = $this->scene;
    Jobs::asTradesman($s->company, new SetJobSite($s->jobId, 'Dlouhá 12, Kolín'));
    Jobs::run($s->company, new KeepEnquiryBrief($s->jobId, 'Vinyl do obýváku.', 'Plocha neznámá.', BriefSide::Customer));
    Jobs::run($s->company, new KeepEnquiryBrief($s->jobId, 'Vzít delší lišty.', '', BriefSide::Company));
    CompanyActions::run($s->company, new AddNotebookEntry('Nákup', 'lepidlo', 2, null, $s->jobId, 'conversation'), actor: $s->tradesman());
    $quote = CompanyActions::run($s->company, new CreateQuote($s->jobId, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($s->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $id = $s->agreed($this->slot);
    $before = [$s->events(), Jobs::events($s->company)];

    $detail = ($this->detail)($id)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJson([
        'id' => $id, 'kind' => 'survey', 'state' => 'agreed', 'proposed_by' => 'tradesman', 'replaces_appointment_id' => null,
        'parts' => [['starts_at' => '2026-11-12T10:00:00+01:00', 'ends_at' => '2026-11-12T11:00:00+01:00']],
        'job' => ['address' => "jobs/{$s->jobId}", 'title' => 'Koupelna Nováková', 'source' => 'manual', 'job_site_address' => 'Dlouhá 12, Kolín'],
        'customer' => ['address' => "people/{$s->customerId}", 'identifiers' => [['type' => 'phone', 'value' => '+420 777 123 456']]],
        'enquiry_note' => 'Vinyl do obýváku.', 'company_note' => 'Vzít delší lišty.',
        'materials' => [['list' => 'Nákup', 'text' => 'lepidlo', 'amount' => '2']],
        'quote' => ['state' => 'sent'],
        'visit' => null,
    ])->assertJsonPath('quote.payable', fn ($payable) => is_string($payable) && str_contains($payable, 'Kč'));
    ApiContract::matches($detail, 'GET', APPOINTMENT_DETAIL);
    expect([$s->events(), Jobs::events($s->company)])->toEqual($before);
});

it('proběhlá návštěva: počet čistých fotek zakázky a vystavená faktura s dnem zaplacení', function () {
    $person = People::run($this->scene->company, new CreatePerson('Jana Dvořáková'))->data['person_id'];
    $s = new Appointments($this->scene->company, $this->scene->workerId, $person, Jobs::create($this->scene->company, $person));
    $id = $s->agreed($this->slot);
    $other = Jobs::create($s->company, $person, 'Jiná zakázka');
    $system = Actor::system($s->company->id);
    $files = app(Files::class);
    $messageOf = function (string $jobId): string {
        $message = Rooms::sms($this->scene->company, '777123456', 'Fotka k zakázce.')->messageId ?? throw new LogicException('Zpráva se neuložila.');
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message)->update(['job_id' => $jobId]);

        return $message;
    };
    $stored = function (string $subject, string $id, string $bytes, bool $trusted = false) use ($files, $system): void {
        $file = $trusted ? $files->storeTrusted($system, FileFixtures::stream($bytes), $subject, $id, 'communication') : $files->storeIncoming($system, FileFixtures::stream($bytes), $subject, $id, 'communication');
        $files->recordScan($system, $file, ScanStatus::Clean);
    };
    // Počítají se čisté příchozí obrázky zakázky: její vlastní, zprávy její kapitoly a doklady; ostatní ne.
    ($this->photo)($s->jobId);
    $stored('message', $messageOf($s->jobId), FileFixtures::png('zprava'));
    $stored('document', DocumentDrafts::create($s->company, job: $s->jobId), FileFixtures::png('doklad'));
    ($this->photo)($s->jobId, clean: false);
    ($this->photo)($other);
    $stored('message', $messageOf($other), FileFixtures::png('cizi-zprava'));
    $stored('document', DocumentDrafts::create($s->company, job: $other), FileFixtures::png('cizi-doklad'));
    $stored('job', $s->jobId, "%PDF-1.4\n%%EOF\n");
    $stored('job', $s->jobId, FileFixtures::png('system'), trusted: true);
    $this->travelTo(Appointments::at('2026-11-12 13:00'));
    ($this->detail)($id)->assertOk()->assertJsonPath('visit', ['photo_count' => 3, 'invoices' => []]);

    $invoice = DocumentDrafts::create($s->company, job: $s->jobId);
    expect(CompanyActions::run($s->company, new IssueDocumentContent($invoice, lumpSum: 237500))->reason)->toBeNull();
    expect(CompanyActions::run($s->company, new RecordManualPayment($invoice, 100000), actor: $s->tradesman())->ok())->toBeTrue();
    // Částečně zaplacená faktura zaplacená není, den zaplacení nemá.
    ($this->detail)($id)->assertOk()->assertJsonPath('visit.invoices.0.paid', false)->assertJsonPath('visit.invoices.0.paid_on', null);
    expect(CompanyActions::run($s->company, new RecordManualPayment($invoice, 137500), actor: $s->tradesman())->ok())->toBeTrue();

    $visit = ($this->detail)($id)->assertOk()->assertJsonPath('visit.invoices', [[
        'address' => "invoices/{$invoice}", 'number' => '2026000001', 'payable' => '2 375 Kč', 'paid' => true, 'paid_on' => '2026-11-12',
    ]]);
    ApiContract::matches($visit, 'GET', APPOINTMENT_DETAIL);
});

it('zrušený termín zákazníka bez adresy a bez telefonu se čte dál, s prázdnými kontakty', function () {
    $s = $this->scene;
    $person = People::run($s->company, new CreatePerson('Jan Malý'))->data['person_id'];
    $other = new Appointments($s->company, $s->workerId, $person, Jobs::create($s->company, $person));
    $id = $other->agreed($this->slot);
    Appointments::ok($other->cancel($other->tradesman(), $id));

    $detail = ($this->detail)($id)->assertOk()->assertJson([
        'state' => 'cancelled', 'customer' => ['name' => 'Jan Malý', 'identifiers' => []],
        'job' => ['job_site_address' => null], 'enquiry_note' => null, 'company_note' => null, 'materials' => [], 'quote' => null, 'visit' => null,
    ]);
    ApiContract::matches($detail, 'GET', APPOINTMENT_DETAIL);
    $this->travelTo(Appointments::at('2026-11-12 13:00'));
    ($this->detail)($id)->assertOk()->assertJsonPath('visit', null);
});

it('podržení čeká na řemeslníka a říká, kdo čas navrhl a do kdy čeká', function () {
    $id = $this->scene->held($this->scene->customer(), $this->slot);

    ($this->detail)($id)->assertOk()->assertJsonPath('state', 'awaiting_tradesman')->assertJsonPath('proposed_by', 'customer')
        ->assertJsonPath('hold_expires_at', '2026-11-10T12:00:00+01:00');
});

it('volné okno se ověří znovu: volné a nabízené, mimo pracovní dobu ne, po podržení ukáže čekající termín', function () {
    $free = $this->withToken($this->token)->getJson(($this->window)())->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
        'starts_at' => '2026-11-12T08:00:00+01:00', 'ends_at' => '2026-11-12T16:00:00+01:00', 'available' => true, 'offered_to_customers' => true, 'proposals' => [],
    ]);
    ApiContract::matches($free, 'GET', WINDOW_DETAIL);
    $this->withToken($this->token)->getJson(($this->window)('2026-11-12T07:00:00+01:00'))->assertOk()
        ->assertJsonPath('available', false)->assertJsonPath('offered_to_customers', false);
    // Dnešek parťák zákazníkům nenabízí (lhůta na potvrzení), volný ale je.
    $this->withToken($this->token)->getJson(($this->window)('2026-11-09T10:00:00+01:00', '2026-11-09T16:00:00+01:00'))->assertOk()
        ->assertJsonPath('starts_at', '2026-11-09T10:00:00+01:00')->assertJsonPath('available', true)->assertJsonPath('offered_to_customers', false);
    // Kratší zbytek okna, než trvá zaměření: volný, ale zaměření se do něj nevejde.
    $this->withToken($this->token)->getJson(($this->window)('2026-11-12T15:30:00+01:00'))->assertOk()
        ->assertJsonPath('available', true)->assertJsonPath('offered_to_customers', false);
    $this->withToken($this->token)->getJson(($this->window)('2026-11-09T07:00:00+01:00', '2026-11-09T08:00:00+01:00'))->assertOk()
        ->assertJsonPath('available', false)->assertJsonPath('offered_to_customers', false);

    $id = $this->scene->held($this->scene->customer(), $this->slot);
    $stale = $this->withToken($this->token)->getJson(($this->window)())->assertOk()
        ->assertJsonPath('available', false)->assertJsonPath('offered_to_customers', false)
        ->assertJsonPath('proposals', [['appointment_id' => $id, 'state' => 'awaiting_tradesman', 'job' => 'Koupelna Nováková', 'customer' => null,
            'start' => '2026-11-12T10:00:00+01:00', 'end' => '2026-11-12T11:00:00+01:00']]);
    ApiContract::matches($stale, 'GET', WINDOW_DETAIL);
    $this->scene->agreed(Appointments::slot('2026-11-12 13:00'));
    $this->withToken($this->token)->getJson(($this->window)())->assertOk()->assertJsonCount(1, 'proposals');
});

it('cizí firma nečte termín ani okno, neexistující termín je 404, kolega čte stejně jako vlastník', function () {
    $id = $this->scene->agreed($this->slot);
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);

    ($this->detail)($id, $token)->assertNotFound();
    $this->withToken($token)->getJson(($this->window)())->assertNotFound();
    $this->withToken($token)->getJson("/api/companies/{$company}/calendar/appointments/{$id}")->assertNotFound();
    ($this->detail)((string) Str::uuid7())->assertNotFound();
    ($this->detail)('neni-uuid')->assertNotFound();

    Companies::addMember($this->scene->company, $user, 'member');
    ($this->detail)($id, $token)->assertOk()->assertJsonPath('id', $id);
});

it('okno bez času, s koncem před začátkem nebo přes dva dny je chyba vstupu', function (string $query) {
    $this->withToken($this->token)->getJson("{$this->base}/window{$query}")->assertUnprocessable();
})->with([
    'bez času' => '',
    'bez posunu pásma' => '?starts_at=2026-11-12T08:00:00&ends_at=2026-11-12T16:00:00',
    'konec před začátkem' => '?'.http_build_query(['starts_at' => '2026-11-12T16:00:00+01:00', 'ends_at' => '2026-11-12T08:00:00+01:00']),
    'přes dva dny' => '?'.http_build_query(['starts_at' => '2026-11-12T08:00:00+01:00', 'ends_at' => '2026-11-13T16:00:00+01:00']),
]);

/** Ťuknutí na „Nech mi volno“ u okna 12. 11. od 8 do 16, není-li řečeno jinak; bez klíče nový klíč. */
$leaveFree = fn (?string $key = null, string $from = '2026-11-12T08:00:00+01:00', string $to = '2026-11-12T16:00:00+01:00', ?string $token = null) => test()->withToken($token ?? test()->token)
    ->withHeader('Idempotency-Key', $key ?? (string) Str::uuid7())->postJson(test()->base.'/window/busy-time', ['starts_at' => $from, 'ends_at' => $to]);
$busyTimes = fn (): array => DB::connection(Connections::OWNER)->table('busy_times')->pluck('id')->all();

it('„Nech mi volno“ zapíše okno jako obsazené: okno přestane být volné a nabízené, opakování se stejným klíčem vrátí původní výsledek', function () use ($leaveFree, $busyTimes) {
    $key = (string) Str::uuid7();

    $first = $leaveFree($key)->assertOk();
    ApiContract::matches($first, 'POST', WINDOW_BUSY_TIME);
    $leaveFree($key)->assertOk()->assertExactJson($first->json());

    expect($busyTimes())->toBe([$first->json('busy_time_id')]);
    $this->withToken($this->token)->getJson(($this->window)())->assertOk()->assertJsonPath('available', false)->assertJsonPath('offered_to_customers', false);
});

it('„Nech mi volno“ u okna, které už řemeslník obsadil, s novým klíčem druhý záznam nezaloží', function () use ($leaveFree, $busyTimes) {
    $first = $leaveFree()->assertOk();

    ApiContract::matches($leaveFree()->assertUnprocessable()->assertJsonPath('code', 'window_not_free'), 'POST', WINDOW_BUSY_TIME);

    expect($busyTimes())->toBe([$first->json('busy_time_id')]);
});

it('„Nech mi volno“ nezapíše okno, ve kterém mezitím vznikl termín', function (string $state) use ($leaveFree, $busyTimes) {
    $this->withToken($this->token)->getJson(($this->window)())->assertOk()->assertJsonPath('available', true);
    $state === 'held' ? $this->scene->held($this->scene->customer(), $this->slot) : $this->scene->agreed($this->slot);

    $leaveFree()->assertUnprocessable()->assertJsonPath('code', 'window_not_free')->assertJsonPath('message', 'Tenhle čas už není celý volný. Nic se nezapsalo.');

    expect($busyTimes())->toBe([]);
})->with(['čekající' => 'held', 'domluvený' => 'agreed']);

it('„Nech mi volno“ nezapíše okno, o kterém kalendář neví, jestli je volné', function () use ($leaveFree, $busyTimes) {
    DB::connection(Connections::OWNER)->table('calendar_settings')->where('company_id', $this->company)->delete();
    $this->withToken($this->token)->getJson(($this->window)())->assertOk()->assertJsonPath('available', null);

    $leaveFree()->assertUnprocessable()->assertJsonPath('code', 'window_unknown');

    expect($busyTimes())->toBe([]);
});

it('„Nech mi volno“ v cizí firmě je 404 a nic nezapíše', function () use ($leaveFree, $busyTimes) {
    ['token' => $stranger] = CompanyDetailsApi::owner($this);

    $leaveFree(token: $stranger)->assertNotFound();

    expect($busyTimes())->toBe([]);
});

it('„Nech mi volno“ u skončeného okna, okna přes dva dny nebo bez klíče řekne důvod a nic nezapíše', function () use ($leaveFree, $busyTimes) {
    $leaveFree(null, '2026-11-06T08:00:00+01:00', '2026-11-06T16:00:00+01:00')->assertUnprocessable()->assertJsonPath('code', 'busy_time_in_past');
    $leaveFree(null, '2026-11-12T08:00:00+01:00', '2026-11-13T16:00:00+01:00')->assertUnprocessable()->assertJsonValidationErrors('ends_at');
    $this->flushHeaders()->withToken($this->token)->postJson("{$this->base}/window/busy-time", ['starts_at' => '2026-11-12T08:00:00+01:00', 'ends_at' => '2026-11-12T16:00:00+01:00'])
        ->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');

    expect($busyTimes())->toBe([]);
});

it('dvě souběžná ťuknutí na „Nech mi volno“ ze dvou zařízení zapíšou okno jednou: druhé čeká na zámek pracovníka', function () use ($busyTimes) {
    $owner = DB::connection(Connections::OWNER);
    $key = TransactionLock::key('appointment_days', "{$this->company}:{$this->scene->workerId}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    $processes = [];
    try {
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'leave_window_free_test'");
            Carbon\Carbon::setTestNow(Carbon\Carbon::parse($argv[3]));
            Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::parse($argv[3]));
            $window = new App\Support\Time\TimeRange(new DateTimeImmutable('2026-11-12T08:00:00+01:00'), new DateTimeImmutable('2026-11-12T16:00:00+01:00'));
            $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), new App\Domain\Appointments\Actions\LeaveWindowFree($argv[2], $window));
            echo $result->ok() ? 'ok' : $result->rejectionCode('');
            PHP;
        foreach ([1, 2] as $_) {
            $processes[] = AppProcess::start($script, [$this->company, $this->scene->workerId, Appointments::at('2026-11-09 09:00')->toIso8601String()]);
        }
        AppProcess::waitUntilBlocked('leave_window_free_test', 2, $processes);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    $outcomes = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $outcomes[] = trim($process->getOutput());
    }

    expect($outcomes)->toEqualCanonicalizing(['ok', 'window_not_free'])->and($busyTimes())->toHaveCount(1);
});
