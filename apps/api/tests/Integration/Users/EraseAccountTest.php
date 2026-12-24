<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\Signing\HandoverSignatureRetention;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\RecordPaperRender;
use App\Domain\Papers\Files\Retention\PaperPdfRetention;
use App\Domain\Papers\Files\Subject\PaperSubject;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\Erasure\FollowUps\ErasureFollowUps;
use App\Domain\Users\Erasure\FollowUps\LastEmail\LastEmail;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\Roles;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Database\DatabaseBackup;
use Tests\Support\Documents\Issuing;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\TablePrivileges;
use Tests\Support\Users\SignIns;

/*
 * Výmaz účtu po ochranné lhůtě (#1627, story #72): `accounts:erase` nad skutečnou registrací a naplněnou firmou.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | konec lhůty, jediný člen | účet i firma pryč i s vystavenými doklady, podepsanými dokumenty, soubory a exporty; zůstane záznam s ID |
 * | lhůta běží, účet obnovený | nic se nesmaže |
 * | ve firmě je ještě někdo další | viz `EraseAccountInSharedCompanyTest` |
 * | účet nejde smazat | nesmaže se z něj nic, provoz dostane upozornění, ostatní účty se smažou |
 * | účet s e-mailem | po výmazu odejde poslední e-mail a adresa zmizí |
 * | e-mail neodejde | účet je smazaný, e-mail se zkouší každou hodinu, nejpozději za den se vzdá a adresa zmizí |
 * | soubor dopsaný až po výmazu | smaže ho další běh |
 * | složka nejde smazat | upozornění, zkusí ji další běh |
 * | obnova ze zálohy | `erasures:copy` to ohlásí, `erasures:repeat` výmaz zopakuje i s firmou |
 * | obnovení účtu předběhne výmaz, který už běží | výmaz počká a účet nechá |
 * | záloha vrátí žádost, kterou uživatel mezitím zrušil | `erasures:repeat` dá aspoň sedm dní, účet se nesmaže |
 * | obnova staršího disku při novější databázi | `erasures:repeat` nechá složky vymazané firmy smazat znovu |
 * | jiný účet a firma | beze změny |
 * | aplikace | výmaz nespustí a záznam nečte |
 * | nový trigger proti mazání řádků bez výjimky pro výmaz | test spadne |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/erase-account-'.Str::uuid7()]);
    app()->forgetInstance(ObjectStore::class);
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    $this->owner = DB::connection(Connections::OWNER);
    // Registrace telefonem: uživatel se souhlasy, zařízením, e-mailem a tokenem a jeho firma.
    $this->register = function (): array {
        $this->flushHeaders();
        $token = SignIns::newUser($this);
        $userId = (string) app(AccessTokens::class)->userId($token);
        $companyId = (string) $this->withToken($token)->getJson('/api/me')->json('companies.0.id');

        return [$userId, Companies::find($companyId)];
    };
    [$this->userId, $this->company] = ($this->register)();
    [$this->otherId, $this->other] = ($this->register)();
    $this->requested = fn (string $userId, string $eraseAt = '-1 minute') => $this->owner->table('account_deletions')
        ->insert(['user_id' => $userId, 'requested_at' => now()->subDays(30), 'erase_at' => CarbonImmutable::now()->modify($eraseAt)]);
    // Kolik řádků účtu a firmy drží která tabulka; bez záznamů o výmazu, ty zůstávají.
    $this->rows = function (string $userId, Company $company): array {
        $counts = [];
        foreach ($this->owner->select("select table_name, column_name from information_schema.columns join information_schema.tables using (table_schema, table_name) where table_schema = 'public' and table_type = 'BASE TABLE' and (column_name in ('company_id', 'user_id') or (column_name = 'id' and table_name in ('users', 'companies')))") as $column) {
            $owned = $this->owner->table($column->table_name)->whereIn($column->column_name, [$userId, $company->id])->count();
            if ($owned > 0 && $column->table_name !== 'erasure_ledger') {
                $counts["{$column->table_name}.{$column->column_name}"] = $owned;
            }
        }
        ksort($counts);

        return $counts;
    };
    $this->folders = fn (Company $company): array => array_values(array_filter(
        [config('files.root')."/{$company->id}", config('files.root')."/exports/{$company->id}"], file_exists(...),
    ));
    $this->store = fn (Company $company, string $subject, string $type, string $class, string $suffix): string => app(Files::class)->storeTrusted(
        Actor::system($company->id), FileFixtures::stream(FileFixtures::png($suffix)), $type, $subject, $class,
    );
    // Firma s vystavenou a zaplacenou fakturou, odeslanou nabídkou, podepsaným protokolem a dokumentem s PDF, zprávou, souborem a exportem.
    $this->fill = function (string $userId, Company $company): void {
        $tradesman = Actor::tradesman($company->id, $userId);
        $issued = Issuing::issue($company, [Issuing::freeRow()]);
        expect($issued->ok())->toBeTrue($issued->reason ?? '');
        expect(CompanyActions::run($company, new RecordManualPayment($issued->data['document_id']), actor: $tradesman)->ok())->toBeTrue();
        Quotes::setState($company, Quotes::create($company, '+420777000333'), 'sent');
        $customer = People::create($company, 'Jana Horáková', '+420777000111');
        $job = Jobs::create($company, $customer);
        $protocol = CompanyActions::run($company, new DraftHandoverProtocol($job, new HandoverContent('Obklad koupelny.', null)), actor: $tradesman)->data['protocol_id'];
        $signature = ($this->store)($company, $job, 'job', HandoverSignatureRetention::NAME, 'podpis');
        expect(CompanyActions::run($company, new SignHandoverProtocol($protocol, 1, $signature), actor: $tradesman)->ok())->toBeTrue();
        // Podepsaný dokument s PDF a Wordem: smazat ho smí jen výmaz účtu (podpis zapíše až #2289, zámek tu nastaví SQL).
        $paper = (string) CompanyActions::run($company, new CreatePaper($job, null, 'Záruční list', [['type' => 'paragraph', 'slots' => ['text' => 'Záruka 24 měsíců.']]], ['customer']), actor: $tradesman)->data['paper_id'];
        $pdf = ($this->store)($company, $paper, PaperSubject::NAME, PaperPdfRetention::NAME, 'dokument');
        expect(CompanyActions::run($company, new RecordPaperRender($paper, 1, $pdf, hash('sha256', FileFixtures::png('dokument')), str_repeat('a', 64), 'fake'), actor: Actor::system($company->id))->ok())->toBeTrue();
        $word = ($this->store)($company, $paper, PaperSubject::NAME, PaperPdfRetention::NAME, 'word');
        expect(CompanyActions::run($company, new RecordPaperRender($paper, 1, $word, hash('sha256', FileFixtures::png('word')), str_repeat('a', 64), 'fake', 'docx'), actor: Actor::system($company->id))->ok())->toBeTrue();
        CompanyActions::run($company, new RunStatement('update papers set locked_at = now() where id = ?', [$paper]));
        Rooms::sms($company, '+420777000111');
        ($this->store)($company, $customer, 'person', 'communication', 'fotka');
        $export = (string) Str::uuid7();
        $store = app(ArchiveStore::class);
        $store->publish($company->id, $export, $store->begin($company->id, $export), now()->addDay());
    };
    // Poslední e-maily, které odešly: adresa a text.
    $this->lastEmails = fn (): array => array_values(array_map(fn (EmailMessage $email) => [$email->to, $email->text], array_filter(
        app(FakeEmailSender::class)->sent(), fn (EmailMessage $email) => $email->subject === LastEmail::SUBJECT,
    )));
    // Poskytovatel e-mailu odpoví `$result`; `null` vrátí falešný ovladač, který e-mail přijme.
    $this->emailAnswers = function (?DispatchResult $result): void {
        $driver = $result === null ? app(FakeEmailSender::class) : Mockery::mock(EmailDriver::class, ['delivers' => true, 'send' => $result]);
        app()->instance(EmailDriver::class, $driver);
        app()->forgetInstance(ErasureFollowUps::class);
    };
    $this->erased = fn (): array => DB::connection(Connections::RETENTION)->table('account_erasures')->orderBy('account_id')->pluck('account_id')->all();
});

afterEach(function () {
    DatabaseBackup::drop();
    File::deleteDirectory(config('files.root'));
});

it('po lhůtě smaže účet i firmu se vším včetně dokladů a souborů, zůstane jen záznam s ID; cizí účet beze změny', function () {
    ($this->fill)($this->userId, $this->company);
    ($this->fill)($this->otherId, $this->other);
    ($this->requested)($this->userId);
    $otherRows = ($this->rows)($this->otherId, $this->other);
    expect(($this->rows)($this->userId, $this->company))->toHaveKeys(['documents.company_id', 'payments.company_id', 'quote_revisions.company_id', 'handover_protocols.company_id', 'paper_renders.company_id', 'domain_events.company_id', 'user_identities.user_id', 'user_emails.user_id'])
        ->and(($this->folders)($this->company))->toHaveCount(2);

    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 1, selhalo: 0.')->assertSuccessful();

    expect(($this->rows)($this->userId, $this->company))->toBe([])
        ->and(($this->folders)($this->company))->toBe([])
        ->and(($this->rows)($this->otherId, $this->other))->toBe($otherRows)
        ->and(($this->folders)($this->other))->toHaveCount(2);
    $record = (array) $this->owner->table('account_erasures')->sole();
    expect(array_keys($record))->toEqualCanonicalizing(['account_id', 'company_ids', 'erased_at', 'files_erased_at'])
        ->and($record['account_id'])->toBe($this->userId)
        ->and($record['company_ids'])->toBe('{'.$this->company->id.'}');

    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 0, selhalo: 0.')->assertSuccessful();
});

it('běžící lhůta ani obnovený účet se nemažou', function () {
    ($this->requested)($this->userId, '+1 minute');
    $before = [($this->rows)($this->userId, $this->company), ($this->rows)($this->otherId, $this->other)];

    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 0, selhalo: 0.')->assertSuccessful();
    // Účet byl ještě na seznamu, ale uživatel ho mezitím obnovil (žádost není), nebo obnovil a požádal znovu (nová lhůta
    // běží). Drží to sama databáze, ne jen výběr účtů v `accounts:erase`.
    $erase = fn (string $userId) => DB::connection(Connections::RETENTION)->scalar('select public.erase_account(?, now(), false)', [$userId]);

    expect($erase($this->otherId))->toBeFalse()
        ->and($erase($this->userId))->toBeFalse()
        ->and([($this->rows)($this->userId, $this->company), ($this->rows)($this->otherId, $this->other)])->toBe($before)
        ->and(($this->erased)())->toBe([]);
});

it('účet, který nejde smazat, zůstane celý, provoz to ví a ostatní účty se smažou', function () {
    ($this->fill)($this->userId, $this->company);
    ($this->requested)($this->userId, '-2 minutes');
    ($this->requested)($this->otherId);
    $before = ($this->rows)($this->userId, $this->company);
    Exceptions::fake();
    Log::spy();
    // Tabulka, o které výmaz neví (nemá `user_id` ani `company_id`), drží uživatele cizím klíčem.
    $this->owner->statement('create table erasure_blockers (holder uuid references users (id) on delete restrict)');
    try {
        $this->owner->table('erasure_blockers')->insert(['holder' => $this->userId]);
        foreach ([1, 0] as $erased) {
            $this->artisan('accounts:erase')->expectsOutputToContain("Smazané účty: {$erased}, selhalo: 1.")->assertFailed();
        }
    } finally {
        $this->owner->statement('drop table erasure_blockers');
    }

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (QueryException $error) => str_contains($error->getMessage(), 'erasure_blockers'));
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => $context === ['user_id' => $this->userId]);
    expect(($this->rows)($this->userId, $this->company))->toBe($before)
        ->and(($this->folders)($this->company))->toHaveCount(2)
        ->and(($this->rows)($this->otherId, $this->other))->toBe([])
        ->and(($this->erased)())->toBe([$this->otherId])
        ->and(($this->lastEmails)())->toHaveCount(1);
});

it('po výmazu odejde na adresu účtu jeden poslední e-mail a adresa nikde nezůstane', function () {
    $address = $this->owner->table('user_emails')->where('user_id', $this->userId)->value('email');
    $this->owner->table('user_emails')->where('user_id', $this->otherId)->delete();
    ($this->requested)($this->userId);
    ($this->requested)($this->otherId);

    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 2, selhalo: 0.')->assertSuccessful();
    $this->artisan('accounts:erase')->assertSuccessful();

    expect(($this->lastEmails)())->toBe([[$address, LastEmail::TEXT]])
        ->and(LastEmail::TEXT)->toBe("Účet v Remeslobotovi je smazaný a obnovit už nejde.\n\nTohle je poslední e-mail, který ti k němu posíláme.")
        ->and(LastEmail::SUBJECT)->toBe('Účet v Remeslobotovi je smazaný')
        ->and($this->owner->table('account_erasure_follow_ups')->count())->toBe(0);
});

it('bez zapnutého odesílání e-mailů výmaz projde a provoz dostane varování bez adresy', function () {
    app()->instance(EmailDriver::class, Mockery::mock(EmailDriver::class, ['delivers' => false]));
    app()->forgetInstance(ErasureFollowUps::class);
    ($this->requested)($this->userId);
    Log::spy();

    $this->artisan('accounts:erase')->assertSuccessful();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context = []) => str_contains($message, 'není zapnuté') && $context === []);
    expect($this->owner->table('account_erasure_follow_ups')->count())->toBe(0);
});

it('e-mail, který neodešel, výmaz nezdrží a zkusí se za hodinu', function (DispatchResult $result) {
    $address = (string) $this->owner->table('user_emails')->where('user_id', $this->userId)->value('email');
    ($this->requested)($this->userId);
    Exceptions::fake();
    ($this->emailAnswers)($result);

    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 1, selhalo: 1.')->assertFailed();
    expect(($this->rows)($this->userId, $this->company))->toBe([]);
    Exceptions::assertReported(fn (RuntimeException $error) => ! str_contains($error->getMessage(), $address));
    $this->travel(59)->minutes();
    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 0, selhalo: 0.')->assertSuccessful();

    ($this->emailAnswers)(null);
    $this->travel(2)->minutes();
    $this->artisan('accounts:erase')->assertSuccessful();
    expect(($this->lastEmails)())->toBe([[$address, LastEmail::TEXT]])
        ->and($this->owner->table('account_erasure_follow_ups')->count())->toBe(0);
})->with([
    'odmítnutý' => fn () => DispatchResult::failed('rejected'),
    'neví se' => fn () => DispatchResult::unknown(),
]);

it('e-mail, který se nepovede do dne, se vzdá: adresa zmizí a provoz to ví', function () {
    ($this->requested)($this->userId);
    Exceptions::fake();
    Log::spy();
    ($this->emailAnswers)(DispatchResult::unknown());

    $this->artisan('accounts:erase')->assertFailed();
    $this->travel(22)->hours();
    $this->artisan('accounts:erase')->assertFailed();
    expect($this->owner->table('account_erasure_follow_ups')->count())->toBe(1);
    Log::shouldNotHaveReceived('critical');

    $this->travel(61)->minutes();
    $this->artisan('accounts:erase')->assertFailed();
    expect($this->owner->table('account_erasure_follow_ups')->count())->toBe(0);
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => $context === ['user_id' => $this->userId, 'kind' => 'last_email']);
    $this->travel(2)->hours();
    $this->artisan('accounts:erase')->assertSuccessful();
});

it('soubory, které se dopsaly až po výmazu, smaže další běh a po hodině už složky nehledá', function () {
    ($this->requested)($this->userId);
    $this->artisan('accounts:erase')->assertSuccessful();
    $late = config('files.root')."/exports/{$this->company->id}";
    File::ensureDirectoryExists($late);
    File::put("{$late}/".Str::uuid7().'.zip', 'x');

    $this->artisan('accounts:erase')->assertSuccessful();
    expect(($this->folders)($this->company))->toBe([])
        ->and($this->owner->table('account_erasures')->value('files_erased_at'))->toBeNull();

    $this->travel(61)->minutes();
    $this->artisan('accounts:erase')->assertSuccessful();
    expect($this->owner->table('account_erasures')->value('files_erased_at'))->not->toBeNull();
});

it('složku, která nejde smazat, ohlásí a zkouší dál, i po hodině', function () {
    ($this->requested)($this->userId);
    $outside = config('files.root').'/jinam';
    File::ensureDirectoryExists($outside);
    symlink($outside, config('files.root')."/{$this->company->id}");
    Exceptions::fake();
    Log::spy();

    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 1, selhalo: 1.')->assertFailed();
    $this->travel(61)->minutes();
    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 0, selhalo: 1.')->assertFailed();
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context) => $context === ['user_id' => $this->userId]);
    expect($this->owner->table('account_erasures')->value('files_erased_at'))->toBeNull();

    unlink(config('files.root')."/{$this->company->id}");
    $this->artisan('accounts:erase')->assertSuccessful();
    expect($this->owner->table('account_erasures')->value('files_erased_at'))->not->toBeNull();
});

it('po obnově ze zálohy se výmaz účtu ohlásí a zopakuje i s firmou, i když v ní žádost ještě není', function () {
    ($this->fill)($this->userId, $this->company);
    $person = People::create($this->company, 'Petr Malý', '+420777000222');
    $otherRows = ($this->rows)($this->otherId, $this->other);
    DatabaseBackup::take();
    CompanyActions::run($this->company, new ErasePerson($person));
    ($this->requested)($this->userId);
    $this->artisan('accounts:erase')->assertSuccessful();
    $this->artisan('erasures:copy')->assertSuccessful();
    expect(config('files.root')."/erasure-ledger/accounts/{$this->userId}.json")->toBeFile();
    DatabaseBackup::restore();
    // Záloha mezi výmazem a odesláním by vrátila i čekající poslední e-mail; opakování ho zahodí.
    $this->owner->table('account_erasure_follow_ups')->insert(['account_id' => $this->userId, 'kind' => 'last_email', 'payload' => 'ucet@example.com', 'erased_at' => now(), 'next_attempt_at' => now()]);
    File::ensureDirectoryExists(config('files.root')."/{$this->company->id}");
    Log::spy();

    $this->artisan('erasures:copy')->expectsOutputToContain('Pusť erasures:repeat.')->assertFailed();
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => $context === ['person_ids' => [$person], 'account_ids' => [$this->userId]]);
    // Člověk zmizí s firmou, sám se už neopakuje.
    $this->artisan('erasures:repeat')->expectsOutputToContain('Zopakované výmazy: 1, selhalo: 0.')->assertSuccessful();
    $this->artisan('accounts:erase')->assertSuccessful();

    expect(($this->rows)($this->userId, $this->company))->toBe([])
        ->and(($this->folders)($this->company))->toBe([])
        ->and(($this->rows)($this->otherId, $this->other))->toBe($otherRows)
        ->and(($this->erased)())->toBe([$this->userId]);
    // Poslední e-mail odešel po prvním výmazu, zopakovaný ho neposílá.
    expect(($this->lastEmails)())->toHaveCount(1);
    $this->artisan('erasures:repeat')->expectsOutputToContain('Zopakované výmazy: 0, selhalo: 0.')->assertSuccessful();
    $this->artisan('erasures:copy')->assertSuccessful();
});

it('obnovení, které ještě není potvrzené, výmaz zastaví: počká na něj a účet nechá', function () {
    ($this->requested)($this->userId);
    $this->owner->beginTransaction();
    $this->owner->table('account_deletions')->where('user_id', $this->userId)->delete();
    $before = ($this->rows)($this->userId, $this->company);
    $erasure = AppProcess::start(<<<'PHP'
        $db = Illuminate\Support\Facades\DB::connection(App\Support\Tenancy\Connections::RETENTION);
        $db->statement("set application_name = 'erase_account_race'");
        echo json_encode($db->scalar('select public.erase_account(?, now(), false)', [$argv[1]]));
        PHP, [$this->userId]);
    try {
        AppProcess::waitUntilBlocked('erase_account_race', 1, [$erasure]);
        $this->owner->commit();
        $erasure->wait();
    } finally {
        if ($this->owner->transactionLevel() > 0) {
            $this->owner->rollBack();
        }
        AppProcess::stop([$erasure]);
    }

    expect(AppProcess::output($erasure))->toBe('false')
        ->and(($this->rows)($this->userId, $this->company))->toBe($before)
        ->and(($this->erased)())->toBe([]);
});

it('žádost, kterou uživatel po záloze zrušil, po obnově databáze účet hned nesmaže', function () {
    $before = ($this->rows)($this->userId, $this->company);
    ($this->requested)($this->userId, '+1 minute');
    ($this->requested)($this->otherId, '+20 days');
    $later = $this->owner->table('account_deletions')->where('user_id', $this->otherId)->value('erase_at');
    DatabaseBackup::take();
    $this->owner->table('account_deletions')->where('user_id', $this->userId)->delete();
    File::ensureDirectoryExists(config('files.root').'/erasure-ledger');
    DatabaseBackup::restore();
    $this->travel(2)->minutes();

    $this->artisan('erasures:repeat')->assertSuccessful();
    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 0, selhalo: 0.')->assertSuccessful();
    $this->travel(6)->days();
    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 0, selhalo: 0.')->assertSuccessful();

    expect(array_diff_key(($this->rows)($this->userId, $this->company), ['account_deletions.user_id' => 1]))->toBe($before)
        ->and($this->owner->table('account_deletions')->where('user_id', $this->otherId)->value('erase_at'))->toBe($later);
    $this->travel(2)->days();
    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 1, selhalo: 0.')->assertSuccessful();
});

it('soubory vymazané firmy, které vrátila obnova samotného disku, smaže opakování výmazů', function () {
    ($this->requested)($this->userId);
    $this->artisan('accounts:erase')->assertSuccessful();
    $this->travel(61)->minutes();
    $this->artisan('accounts:erase')->assertSuccessful();
    $this->artisan('erasures:copy')->assertSuccessful();
    File::ensureDirectoryExists(config('files.root')."/{$this->company->id}/aa");
    File::ensureDirectoryExists(config('files.root')."/exports/{$this->company->id}");

    $this->artisan('erasures:repeat')->expectsOutputToContain('Zopakované výmazy: 0, selhalo: 0.')->assertSuccessful();
    $this->artisan('accounts:erase')->assertSuccessful();

    expect(($this->folders)($this->company))->toBe([])
        ->and($this->owner->table('account_erasures')->value('files_erased_at'))->not->toBeNull();
});

it('výmaz spustí jen retenční role a přímo z tabulek firmy nic nesmaže; aplikace záznam ani nečte', function () {
    ($this->requested)($this->userId);

    expect(fn () => DB::scalar('select public.erase_account(?, now(), true)', [$this->userId]))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::connection(Connections::RETENTION)->table('documents')->delete())->toThrow(QueryException::class, 'permission denied')
        ->and(TablePrivileges::for(Roles::APP, 'account_erasures'))->toBe([])
        ->and(TablePrivileges::for(Roles::RETENTION, 'account_erasures'))->toBe(['select'])
        ->and(TablePrivileges::for(Roles::APP, 'account_erasure_follow_ups'))->toBe([]);
});

it('každý trigger, který se pouští na smazání řádku, výmaz účtu pustí', function () {
    $blocking = $this->owner->select("select t.tgname from pg_trigger t join pg_class c on c.oid = t.tgrelid where c.relnamespace = 'public'::regnamespace and not t.tgisinternal and t.tgtype & 1 = 1 and t.tgtype & 8 = 8 and pg_get_triggerdef(t.oid) not ilike '%when ((session_user <> ''".Roles::RETENTION."''%'");

    expect(array_column($blocking, 'tgname'))->toBe([], "Trigger v migraci založ s podmínkou `when (session_user <> '".Roles::RETENTION."')`, jinak výmaz účtu (`erase_account`) skončí chybou.");
});

it('výmaz běží sám každých pět minut', function () {
    $event = collect(app(Schedule::class)->events())->first(fn (Event $event) => str_contains((string) $event->command, 'accounts:erase'));

    expect($event?->expression)->toBe('*/5 * * * *');
});
