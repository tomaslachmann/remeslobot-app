<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Membership;
use App\Domain\Dictation\Actions\StartDictation;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Users\AccessTokens;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Database\DatabaseBackup;
use Tests\Support\Documents\Issuing;
use Tests\Support\Memories;
use Tests\Support\Users\SignIns;

/*
 * Výmaz účtu z firmy, ve které je ještě někdo další (#1627; story #72, UC-6: „maže se jen jeho členství a účet“).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | dva členové, jeden smaže účet | zmizí jeho účet a řádky s jeho ID, členstvím nebo diktátem (zbytek TODO(#582)), z členství zbyde kostra s ID; doklady, termíny, soubory a kolega beze změny |
 * | potom smaže účet i druhý | firma zmizí celá i s kostrou prvního |
 * | oba účty po lhůtě v jednom běhu | firma zmizí celá |
 * | oba účty naráz ve dvou transakcích | druhý počká na firmu a smaže ji, bez lidí nezůstane |
 * | dalším je jen pozvaný, který pozvání nepřijal | firma zůstane |
 * | obnova ze zálohy starší než kolega | účet se smaže znovu, firma zůstane |
 * | obnova ze zálohy, kde byli oba | smaže se znovu všechno |
 * | firemní tabulka s cizím klíčem na osobní řádky | test spadne, výmaz by na ní skončil chybou |
 */

uses(CleanDatabase::class);

/** Sloupce, podle kterých řádek firmy patří jednomu členovi. */
const PERSONAL_COLUMNS = ['user_id', 'membership_id', 'dictation_id'];

/** Výmaz účtu `$argv[1]` v samostatném procesu. */
const ACCOUNT_ERASURE_SCRIPT = <<<'PHP'
    $db = Illuminate\Support\Facades\DB::connection(App\Support\Tenancy\Connections::RETENTION);
    $db->statement("set application_name = 'account_erasure_test'");
    echo json_encode($db->scalar('select public.erase_account(?, now(), false)', [$argv[1]]));
    PHP;

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/erase-shared-'.Str::uuid7()]);
    app()->forgetInstance(ObjectStore::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-23 10:00', 'Europe/Prague'));
    $this->owner = DB::connection(Connections::OWNER);
    $token = SignIns::newUser($this);
    $this->userId = (string) app(AccessTokens::class)->userId($token);
    $this->company = Companies::find((string) $this->withToken($token)->getJson('/api/me')->json('companies.0.id'));
    $this->folder = config('files.root')."/{$this->company->id}";
    File::ensureDirectoryExists($this->folder);
    $this->join = function (): string {
        $colleague = Companies::user();
        Companies::addMember($this->company, $colleague);

        return $colleague->id;
    };
    $this->due = fn (string $userId) => $this->owner->table('account_deletions')
        ->insert(['user_id' => $userId, 'requested_at' => now()->subDays(30), 'erase_at' => now()->subMinute()]);
    $this->columns = fn (): array => array_reduce(
        $this->owner->select("select table_name, column_name from information_schema.columns join information_schema.tables using (table_schema, table_name) where table_schema = 'public' and table_type = 'BASE TABLE' order by table_name, column_name"),
        fn (array $tables, object $column) => [...$tables, $column->table_name => [...$tables[$column->table_name] ?? [], $column->column_name]],
        [],
    );
    // Počty řádků firmy podle tabulek; s `$member` jen řádky, které patří jemu.
    $this->rows = function (?string $member = null): array {
        $ids = $member === null ? [] : [
            $member, ...$this->owner->table('memberships')->where('user_id', $member)->pluck('id'), ...$this->owner->table('dictations')->where('user_id', $member)->pluck('id'),
        ];
        $counts = [];
        foreach (($this->columns)() as $table => $columns) {
            $personal = array_intersect(PERSONAL_COLUMNS, $columns);
            if (! in_array('company_id', $columns, true) || $table === 'erasure_ledger' || ($member !== null && ($personal === [] || $table === 'memberships'))) {
                continue;
            }
            $query = $this->owner->table($table)->where('company_id', $this->company->id);
            if ($member !== null) {
                $query->where(fn ($where) => array_map(fn (string $column) => $where->orWhereIn($column, $ids), $personal));
            }
            $counts[$table] = $query->count();
        }

        return array_filter($counts);
    };
    // Osobní řádky člena: rozhovor, diktát, paměť o něm, soukromý čas, oslovení; a firemní: faktura a jeho termín.
    $this->fill = function (): void {
        $scene = Appointments::scene($this->company, workerId: $this->userId);
        $this->appointmentId = $scene->agreed(Appointments::slot('2027-01-05 09:00'));
        $scene->calendarRow('busy_times', ['during' => '[2027-01-06 08:00+01,2027-01-06 09:00+01)', 'source' => 'said', 'created_at' => now(), 'updated_at' => now()]);
        expect(Issuing::issue($this->company, [Issuing::freeRow()])->ok())->toBeTrue()
            ->and(Conversations::assistantText($this->company, $this->userId)->ok())->toBeTrue();
        $tradesman = Actor::tradesman($this->company->id, $this->userId);
        $dictation = CompanyActions::run($this->company, new StartDictation($this->userId), actor: $tradesman)->data['dictation_id'];
        $this->owner->table('dictation_segments')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'dictation_id' => $dictation,
            'seq' => 1, 'segment_id' => 's1', 'position' => 0, 'content' => 'Zítra jedu na Zličín.', 'start_ms' => 0, 'end_ms' => 900,
        ]);
        $about = Memories::id(Memories::remember($this->company, 'Mezi 12 a 13 má klid.', 'tradesman', $this->userId, actor: $tradesman));
        $this->correction = Memories::id(Memories::remember($this->company, 'Mezi 12 a 13 se nevolá.', actor: $tradesman));
        $this->owner->table('memories')->where('id', $this->correction)->update(['supersedes_id' => $about]);
        $this->owner->table('memberships')->where('user_id', $this->userId)->update(['salutation' => 'Mirku', 'home_base_address' => 'Dlouhá 1, Praha', 'address_form' => 'formal']);
        $this->owner->table('room_messages')->where('company_id', $this->company->id)->update(['author_user_id' => $this->userId]);
    };
});

afterEach(function () {
    DatabaseBackup::drop();
    File::deleteDirectory(config('files.root'));
});

it('z firmy s kolegou zmizí jen účet a osobní řádky; s druhým účtem pak zmizí firma celá', function () {
    ($this->fill)();
    $colleagueId = ($this->join)();
    Conversations::assistantText($this->company, $colleagueId);
    ($this->due)($this->userId);
    [$before, $personal] = [($this->rows)(), ($this->rows)($this->userId)];
    expect($personal)->toHaveKeys(['conversation_entries', 'dictations', 'dictation_segments', 'memories', 'busy_times']);

    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 1, selhalo: 0.')->assertSuccessful();

    $kept = array_filter(array_map(fn (string $table) => $before[$table] - ($personal[$table] ?? 0), array_combine(array_keys($before), array_keys($before))));
    expect(($this->rows)())->toBe($kept)
        ->and($kept)->toHaveKeys(['documents', 'appointments', 'appointment_days', 'jobs', 'persons', 'conversation_entries', 'memories'])
        ->and($this->owner->table('users')->where('id', $this->userId)->exists())->toBeFalse()
        ->and($this->owner->table('user_identities')->where('user_id', $this->userId)->exists())->toBeFalse()
        ->and($this->owner->table('appointments')->where('id', $this->appointmentId)->value('worker_user_id'))->toBe($this->userId)
        ->and($this->owner->table('memories')->where('id', $this->correction)->value('supersedes_id'))->toBeNull()
        ->and($this->owner->table('room_messages')->whereNotNull('author_user_id')->exists())->toBeFalse()
        ->and($this->folder)->toBeDirectory()
        ->and(CompanyContext::run($this->company->id, fn () => Membership::activeUserIds()))->toBe([$colleagueId]);
    $shell = (array) $this->owner->table('memberships')->where('user_id', $this->userId)->sole();
    expect(array_intersect_key($shell, array_flip(['state', 'account_id', 'salutation', 'home_base_address', 'address_form'])))
        ->toEqualCanonicalizing(['state' => 'erased', 'account_id' => null, 'salutation' => null, 'home_base_address' => null, 'address_form' => 'informal'])
        ->and($this->owner->table('account_erasures')->where('account_id', $this->userId)->value('company_ids'))->toBe('{}');

    ($this->due)($colleagueId);
    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 1, selhalo: 0.')->assertSuccessful();
    expect(($this->rows)())->toBe([])
        ->and($this->owner->table('companies')->where('id', $this->company->id)->exists())->toBeFalse()
        ->and($this->folder)->not->toBeDirectory();
});

it('dva účty jedné firmy po lhůtě v jednom běhu smažou i firmu a obnova ze zálohy všechno zopakuje', function () {
    ($this->fill)();
    $colleagueId = ($this->join)();
    DatabaseBackup::take();
    ($this->due)($this->userId);
    ($this->due)($colleagueId);

    $this->artisan('accounts:erase')->expectsOutputToContain('Smazané účty: 2, selhalo: 0.')->assertSuccessful();
    expect(($this->rows)())->toBe([])->and($this->folder)->not->toBeDirectory();

    $this->artisan('erasures:copy')->assertSuccessful();
    DatabaseBackup::restore();
    expect(($this->rows)())->not->toBe([]);
    $this->artisan('erasures:repeat')->expectsOutputToContain('Zopakované výmazy: 2, selhalo: 0.')->assertSuccessful();
    expect(($this->rows)())->toBe([])
        ->and($this->owner->table('users')->whereIn('id', [$this->userId, $colleagueId])->exists())->toBeFalse();
});

it('dva účty jedné firmy mazané naráz: druhý počká a firma nezůstane bez lidí', function () {
    $members = [$this->userId, ($this->join)()];
    array_map($this->due, $members);
    $processes = [];
    $this->owner->beginTransaction();
    try {
        $this->owner->select('select id from companies where id = ? for update', [$this->company->id]);
        foreach ($members as $member) {
            $processes[] = AppProcess::start(ACCOUNT_ERASURE_SCRIPT, [$member]);
        }
        AppProcess::waitUntilBlocked('account_erasure_test', 2, $processes, seconds: 30);
    } finally {
        $this->owner->rollBack();
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->getOutput())->toBe('true', AppProcess::output($process));
    }

    expect($this->owner->table('users')->whereIn('id', $members)->exists())->toBeFalse()
        ->and($this->owner->table('companies')->where('id', $this->company->id)->exists())->toBeFalse()
        ->and(($this->rows)())->toBe([]);
});

it('firmu s pozvaným, který pozvání ještě nepřijal, výmaz nechá', function () {
    app(Actions::class)->run(Actor::system($this->company->id), new AddMember(Companies::user()->id, 'owner'));
    ($this->due)($this->userId);

    $this->artisan('accounts:erase')->assertSuccessful();

    expect($this->owner->table('memberships')->where('company_id', $this->company->id)->orderBy('state')->pluck('state')->all())->toBe(['erased', 'pending'])
        ->and($this->owner->table('companies')->where('id', $this->company->id)->exists())->toBeTrue();
});

it('obnova ze zálohy starší než kolega firmu, která výmaz přežila, nesmaže', function () {
    ($this->fill)();
    DatabaseBackup::take();
    $documents = ($this->rows)()['documents'];
    ($this->join)();
    ($this->due)($this->userId);
    $this->artisan('accounts:erase')->assertSuccessful();
    $this->artisan('erasures:copy')->assertSuccessful();
    DatabaseBackup::restore();

    $this->artisan('erasures:repeat')->expectsOutputToContain('Zopakované výmazy: 1, selhalo: 0.')->assertSuccessful();
    $this->artisan('accounts:erase')->assertSuccessful();

    expect($this->owner->table('users')->where('id', $this->userId)->exists())->toBeFalse()
        ->and(($this->rows)()['documents'])->toBe($documents)
        ->and($this->owner->table('memberships')->where('company_id', $this->company->id)->pluck('state')->all())->toBe(['erased'])
        ->and($this->folder)->toBeDirectory();
});

it('na osobní řádky člena odkazují cizím klíčem jen jiné osobní řádky', function () {
    $columns = ($this->columns)();
    $isPersonal = fn (string $table): bool => $table !== 'memberships' && array_intersect(PERSONAL_COLUMNS, $columns[$table]) !== [];
    $keys = $this->owner->select("select conrelid::regclass::text as child, confrelid::regclass::text as parent from pg_constraint where contype = 'f' and connamespace = 'public'::regnamespace");
    $blocking = array_filter($keys, fn (object $key) => $isPersonal($key->parent) && in_array('company_id', $columns[$key->child], true) && ! $isPersonal($key->child));

    expect(array_values(array_map(fn (object $key) => "{$key->child} → {$key->parent}", $blocking)))
        ->toBe([], 'Výmaz účtu z firmy s dalším člověkem (`erase_account`) musí vědět, co s tímhle řádkem udělat.');
});
