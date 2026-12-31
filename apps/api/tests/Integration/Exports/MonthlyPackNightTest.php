<?php

use App\Domain\Company\Company;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\Events\EventConsumers;
use App\Domain\Exports\CompanyExport;
use App\Domain\People\Actions\ErasePerson;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Push\TradesmanPhone;
use Tests\Support\Queue\InProcessWorker;
use Tests\Support\Rules;
use Tests\Support\Scheduling\ActivityRuns;

/*
 * Noc v celém průchodu měsíčního balíku (#2533): od plánovače přes skutečnou databázovou frontu, složení, kartu a e-mail
 * až po telefon. S balíkem, který složila sama, Bára přijde od ranní porady do 22:00, a je-li porada na noc dohodnutá, ještě
 * dvě hodiny po ní. Co se dokončí jindy, počká na nejbližší ranní poradu. 2. 11. 2026 je první pracovní den.
 */

uses(CleanDatabase::class);

const NIGHT_PACK_CARD = 'Poslat balík pro účetní za říjen 2026 na jana@ucto.cz (Jana Účetní)? Odkaz v e-mailu bude platit 14 dní.';

const NIGHT_PACK_SENT = 'Balík pro účetní za říjen 2026 odešel e-mailem.';

const NIGHT_PACK_FAILED = 'Balík pro účetní za říjen 2026 se nepodařilo připravit. Zkus to prosím znovu.';

const NIGHT_PACK_QUESTION = 'Balík za říjen 2026 je připravený. Účetní zatím nemám zapsanou. Napiš mi její jméno a e-mail.';

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/pack-night-'.Str::uuid7(), 'queue.default' => 'database']);
    InProcessWorker::swap($this->app);
    Outbound::at('2026-10-20 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->customer = People::create($this->company, 'Karel Zákazník', '+420602555333');
    $this->phone = TradesmanPhone::of($this->company->id, Proposals::tradesman($this->company));
    AccountantPacks::cost($this->company);
    /** Nastaví dohody: samostatnost poslání, kdy dát vědět, čas ranní porady a jestli je zapsaná účetní. */
    $this->agreed = function (?string $level, ?string $mode = null, ?string $briefing = null, bool $accountant = true): void {
        Rules::activity($this->company, true);
        $accountant && AccountantPacks::accountant($this->company);
        $level === null || Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => $level, 'area' => 'accountant_pack']);
        $mode === null || Rules::written($this->company, 'notify', 'company', $this->company->id, ['mode' => $mode, 'topic' => 'accountant_pack']);
        $briefing === null || Rules::id(Rules::agree($this->company, 'briefing_time', 'company', null, Rules::COMPOSED, ['morning' => $briefing, 'evening' => '23:59']));
        app(EventConsumers::class)->run();
    };
    $this->work = fn (string $queue): int => Artisan::call('queue:work', ['connection' => 'database', '--queue' => $queue, '--stop-when-empty' => true, '--sleep' => 0]);
    /** Plánovač v `$local` balík spustí; skládání zůstane ve frontě exportů. */
    $this->started = function (string $local): void {
        Outbound::at($local);
        ActivityRuns::minute();
        ($this->work)('default');
        expect(CompanyContext::run($this->company->id, fn () => CompanyExport::query()->sole()->state))->toBe(CompanyExport::PREPARING);
    };
    /** Workery obou front, odchozí zprávy a konzumenti událostí v `$local`; vrátí, co už zabzučelo a komu odešel e-mail. */
    $this->workers = function (string $local, bool $missing = false): array {
        Outbound::at($local);
        ($this->work)('exports');
        $missing && DB::connection(Connections::OWNER)->table('company_exports')->update(['missing' => 1]);
        // Teď, po minutě na vrácení e-mailu a po okně, ve kterém se oznámení na telefon slučují.
        foreach ([0, 61, 90] as $seconds) {
            $moment = CarbonImmutable::parse($local, 'Europe/Prague')->addSeconds($seconds)->format('Y-m-d H:i:s');
            Outbound::at($moment);
            app(EventConsumers::class)->run();
            Outbound::dispatch($moment);
            ($this->work)('default');
            app(EventConsumers::class)->run();
        }

        return [$this->phone->received(), array_map(fn (EmailMessage $email) => $email->to, app(FakeEmailSender::class)->sent())];
    };
    /** Místo složky archivů je soubor: složení spadne všemi pokusy. */
    $this->failing = function (): void {
        File::deleteDirectory(config('files.root'));
        File::put(config('files.root'), '');
    };
    /** Vymaže zákazníka, o kterém balík mluvit mohl: neodeslané balíky tím přestanou platit. */
    $this->erase = function (): void {
        expect(People::run($this->company, new ErasePerson($this->customer))->ok())->toBeTrue();
    };
    $this->notices = fn (): int => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->count());
});

afterEach(function () {
    File::deleteDirectory(config('files.root'));
    Outbound::resetClock();
});

it('balík spuštěný ve 21:59 a složený ve 22:15 řekne a pošle až ráno, právě jednou', function (array $agreed, bool $missing, string $told, array $emails) {
    ($this->agreed)(...$agreed);
    ($this->started)('2026-11-02 21:59');

    expect(($this->workers)('2026-11-02 22:15', $missing))->toBe([[], []])
        ->and(($this->notices)())->toBe(0)
        ->and(($this->workers)('2026-11-03 06:50'))->toBe([[], []]);

    $morning = ($this->workers)('2026-11-03 07:00');
    expect($morning)->toBe([[$told], $emails])
        ->and(($this->workers)('2026-11-03 07:30'))->toBe($morning)
        ->and(($this->workers)('2026-11-04 07:00'))->toBe($morning);
})->with([
    'zeptej se' => [['ask'], false, NIGHT_PACK_CARD, []],
    'posílej sama' => [['act'], false, NIGHT_PACK_SENT, ['jana@ucto.cz']],
    'posílej sama a neotravuj, neúplný' => [['act', 'log'], true, NIGHT_PACK_SENT.' Něco v balíku chybí, seznam je v něm přiložený.', ['jana@ucto.cz']],
    'bez účetní' => [['act', 'log', null, false], false, NIGHT_PACK_QUESTION, []],
]);

it('balík, který se v noci nepodařilo složit, ohlásí až ráno, právě jednou', function () {
    ($this->agreed)('act');
    ($this->started)('2026-11-02 21:59');
    ($this->failing)();

    foreach (['22:15', '22:20', '22:30'] as $attempt) {
        expect(($this->workers)("2026-11-02 {$attempt}"))->toBe([[], []]);
    }
    expect(CompanyContext::run($this->company->id, fn () => CompanyExport::query()->sole()->state))->toBe(CompanyExport::FAILED)
        ->and(($this->workers)('2026-11-03 07:00'))->toBe([[NIGHT_PACK_FAILED], []])
        ->and(($this->workers)('2026-11-03 08:00'))->toBe([[NIGHT_PACK_FAILED], []]);
    File::delete(config('files.root'));
});

it('balík nejde složit ve dne: po prvním a druhém pokusu ticho, po třetím to řemeslník uslyší právě jednou i s „nedávej vědět“', function (string $mode) {
    ($this->agreed)('act', $mode);
    ($this->started)('2026-11-02 08:00');
    ($this->failing)();

    foreach (['08:01', '08:05'] as $attempt) {
        expect(($this->workers)("2026-11-02 {$attempt}"))->toBe([[], []])->and(($this->notices)())->toBe(0);
    }
    foreach (['08:10', '08:20'] as $after) {
        expect(($this->workers)("2026-11-02 {$after}"))->toBe([[NIGHT_PACK_FAILED], []])->and(($this->notices)())->toBe(1);
    }
    File::delete(config('files.root'));
})->with(['quiet', 'log']);

it('oznámení o nesloženém balíku spadne třikrát: neztratí se a přijde právě jednou, ve dne i ráno', function (string $start, array $attempts, array $announcements, string $told) {
    ($this->agreed)('act', 'log');
    ($this->started)($start);
    ($this->failing)();
    $failures = 0;
    DB::listen(function (QueryExecuted $query) use (&$failures): void {
        if (str_starts_with($query->sql, 'insert into "proposals"') && $failures < 3) {
            $failures++;
            throw new RuntimeException('Databáze neodpovídá.');
        }
    });

    foreach ([...$attempts, ...$announcements] as $at) {
        expect(($this->workers)($at))->toBe([[], []]);
    }
    expect($failures)->toBe(3)
        ->and(($this->workers)($told))->toBe([[NIGHT_PACK_FAILED], []])
        ->and(($this->workers)(CarbonImmutable::parse($told)->addHour()->format('Y-m-d H:i')))->toBe([[NIGHT_PACK_FAILED], []]);
    File::delete(config('files.root'));
})->with([
    've dne' => ['2026-11-02 08:00', ['2026-11-02 08:01', '2026-11-02 08:05', '2026-11-02 08:10'], ['2026-11-02 08:15', '2026-11-02 08:20'], '2026-11-02 08:35'],
    'ráno' => ['2026-11-02 21:59', ['2026-11-02 22:15', '2026-11-02 22:20', '2026-11-02 22:30'], ['2026-11-03 07:00', '2026-11-03 07:05', '2026-11-03 07:10'], '2026-11-03 07:25'],
]);

it('výmaz člověka zahodí balík, o kterém řemeslník ještě neví: ozve se právě jednou i s „nedávej vědět“, v noci až ráno', function (string $mode, string $start, ?string $built, string $erased, string $told) {
    ($this->agreed)('act', $mode);
    ($this->started)($start);
    $built === null || ($this->workers)($built);
    Outbound::at($erased);
    ($this->erase)();

    expect($this->phone->received())->toBe([])
        ->and(($this->workers)($told))->toBe([[NIGHT_PACK_FAILED], []])
        ->and(($this->workers)(CarbonImmutable::parse($told)->addHour()->format('Y-m-d H:i')))->toBe([[NIGHT_PACK_FAILED], []]);
})->with(['quiet', 'log'])->with([
    'připravuje se ve dne' => ['2026-11-02 08:00', null, '2026-11-02 08:01', '2026-11-02 08:02'],
    'připravuje se v noci' => ['2026-11-02 21:59', null, '2026-11-02 22:10', '2026-11-03 07:00'],
    'hotový čeká na ráno' => ['2026-11-02 21:59', '2026-11-02 22:15', '2026-11-02 23:00', '2026-11-03 07:00'],
]);

it('výmaz člověka v noci: o balíku, který řemeslník mezitím poslal nebo si o něj řekl znovu, ani po vypnutí činnosti ráno nic nepřijde', function (Closure $meanwhile) {
    ($this->agreed)('act');
    ($this->started)('2026-11-02 21:59');
    ($this->workers)('2026-11-02 22:15');
    Outbound::at('2026-11-02 22:40');
    $meanwhile($this->company);
    $before = ($this->workers)('2026-11-02 22:40');
    Outbound::at('2026-11-02 23:00');
    ($this->erase)();

    expect(($this->workers)('2026-11-03 07:00'))->toBe($before)
        ->and($before[0])->not->toContain(NIGHT_PACK_FAILED);
})->with([
    'odeslaný' => [fn (Company $company) => AccountantPacks::send($company, (string) DB::connection(Connections::OWNER)->table('person_roles')->where('role', 'accountant')->value('person_id'), CompanyContext::run($company->id, fn () => CompanyExport::query()->sole()->id))],
    'nahrazený' => [fn (Company $company) => AccountantPacks::pack($company, '2026-10-01')],
    'vypnutá činnost' => [fn (Company $company) => Rules::activity($company, false)],
]);

it('balík se v noci nepodařilo složit a řemeslník si řekl o nový: ráno je ticho', function () {
    ($this->agreed)('ask');
    ($this->started)('2026-11-02 21:59');
    ($this->failing)();
    foreach (['22:15', '22:20', '22:30'] as $attempt) {
        ($this->workers)("2026-11-02 {$attempt}");
    }
    File::delete(config('files.root'));
    Outbound::at('2026-11-02 22:40');
    AccountantPacks::pack($this->company, '2026-10-01');

    $asked = ($this->workers)('2026-11-02 22:40');
    expect($asked)->toBe([[NIGHT_PACK_CARD], []])
        ->and(($this->workers)('2026-11-03 07:00'))->toBe($asked);
});

it('před 22:00 odejde hned; po poradě dohodnuté na noc taky, ale jen dvě hodiny', function (?string $briefing, string $start, string $done, bool $now) {
    ($this->agreed)('act', briefing: $briefing);
    ($this->started)($start);

    expect(($this->workers)($done))->toBe($now ? [[NIGHT_PACK_SENT], ['jana@ucto.cz']] : [[], []]);
})->with([
    // Workery v testu končí 90 sekund po složení: e-mail i oznámení stihnou odejít do 22:00.
    '21:53 → 21:54' => [null, '2026-11-02 21:53', '2026-11-02 21:54', true],
    '21:58 → 21:58:30, dispečer by e-mail vzal až ve 22:00' => [null, '2026-11-02 21:58', '2026-11-02 21:58:30', false],
    '21:59 → 21:59:30, e-mail by odešel až po 22:00' => [null, '2026-11-02 21:59', '2026-11-02 21:59:30', false],
    '21:59 → 6:59:30, před ranní poradou' => [null, '2026-11-02 21:59', '2026-11-03 06:59:30', false],
    'porada ve 23:30 → 23:30' => ['23:30', '2026-11-02 23:30', '2026-11-02 23:30', true],
    'porada v 5:30 → 5:35' => ['05:30', '2026-11-02 05:30', '2026-11-02 05:35', true],
    'porada ve 23:30 → 23:45' => ['23:30', '2026-11-02 23:30', '2026-11-02 23:45', true],
    'porada ve 23:30 → 0:30' => ['23:30', '2026-11-02 23:30', '2026-11-03 00:30', true],
    'porada ve 23:30 → 1:30' => ['23:30', '2026-11-02 23:30', '2026-11-03 01:30', false],
    'porada v 5:30, spuštěno ve 21:59 → 22:15' => ['05:30', '2026-11-02 21:59', '2026-11-02 22:15', false],
]);

it('ráno platí dohody, jaké jsou ráno: vypnutá činnost mlčí, odvolané „posílej sama“ dá kartu', function (Closure $change, array $morning) {
    ($this->agreed)('act');
    ($this->started)('2026-11-02 21:59');
    ($this->workers)('2026-11-02 22:15');
    Outbound::at('2026-11-02 23:00');
    $change($this->company);

    expect(($this->workers)('2026-11-03 07:00'))->toBe([$morning, []]);
})->with([
    'vypnutá činnost' => [fn (Company $company) => Rules::activity($company, false), []],
    'zákaz psát účetní' => [fn (Company $company) => Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'accountant_pack']), [NIGHT_PACK_CARD]],
]);

it('vyžádaný balík přijde hned i v noci a ráno se nic neopakuje', function (string $level, bool $prepared) {
    ($this->agreed)($level);
    if ($prepared) {
        // Bára už balík složila sama a čeká s ním na ráno.
        ($this->started)('2026-11-02 21:59');
        ($this->workers)('2026-11-02 22:10');
    }
    Outbound::at('2026-11-02 22:15');
    AccountantPacks::pack($this->company, '2026-10-01');

    $asked = ($this->workers)('2026-11-02 22:15');
    expect($asked)->toBe([[NIGHT_PACK_CARD], []])
        ->and(($this->workers)('2026-11-03 07:00'))->toBe($asked);
})->with(['ask', 'act'])->with(['jen vyžádaný' => false, 'po balíku, který čeká na ráno' => true]);

it('složený ve 21:59:30 počká do rána celý, i karta, a ráno přijde právě jednou', function (string $level, array $morning) {
    ($this->agreed)($level);
    ($this->started)('2026-11-02 21:59');

    expect(($this->workers)('2026-11-02 21:59:30'))->toBe([[], []])
        ->and(($this->workers)('2026-11-03 07:00'))->toBe($morning)
        ->and(($this->workers)('2026-11-03 08:00'))->toBe($morning);
})->with([
    'zeptej se' => ['ask', [[NIGHT_PACK_CARD], []]],
    'posílej sama' => ['act', [[NIGHT_PACK_SENT], ['jana@ucto.cz']]],
]);
