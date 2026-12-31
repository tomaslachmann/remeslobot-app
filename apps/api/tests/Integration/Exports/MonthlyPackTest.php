<?php

use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\Membership;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Events\EventConsumers;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Proposals;
use Tests\Support\Rules;
use Tests\Support\Scheduling\ActivityRuns;

/*
 * Měsíční balík pro účetní (#1625, #2442): první pracovní den měsíce v čase ranní porady se v pásmu firmy spustí balík za
 * uplynulý měsíc, jednou. 1. 11. 2026 je neděle, první pracovní den pondělí 2. 11.; Praha je UTC+1, sedm ráno je 06:00 UTC.
 * Co s hotovým balíkem udělají dohody, drží MonthlyPackAgreementsTest.
 */

uses(CleanDatabase::class);

const MONTH_OPENING = '2026-11-02 06:00Z';

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/monthly-pack-'.Str::uuid7()]);
    Queue::fake([BuildExport::class]);
    $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00Z'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Proposals::tradesman($this->company);
    Rules::activity($this->company, true);
});

afterEach(fn () => File::deleteDirectory(config('files.root')));

/** Pracovní dny firmy (1 = pondělí), každý 8–16. */
function monthlyPackWeek(Company $company, array $days): void
{
    expect(CompanyActions::run($company, new SetCalendarSettings(array_fill_keys($days, [['08:00', '16:00']]), 60, null))->ok())->toBeTrue();
}

function monthlyPackBriefing(Company $company, string $morning): void
{
    Rules::id(Rules::agree($company, 'briefing_time', 'company', null, Rules::COMPOSED, ['morning' => $morning, 'evening' => '23:59']));
}

/** Plánovač v okamžiku `$instant`. */
function monthlyPackAt(string $instant = MONTH_OPENING): void
{
    test()->travelTo(CarbonImmutable::parse($instant));
    ActivityRuns::minute();
}

/** Měsíc balíku a čas příštího běhu z plánu firmy; `null`, když činnost řádek nemá. */
function monthlyPackPlanned(Company $company): ?array
{
    return ActivityRuns::planned($company)['accountant_pack'] ?? null;
}

/** @return list<array{string, string|null, string}> druh, měsíc a stav exportů firmy od nejstaršího */
function monthlyPacks(Company $company): array
{
    return CompanyContext::run($company->id, fn () => CompanyExport::query()->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (CompanyExport $export) => [$export->kind, $export->month, $export->state])->all());
}

/** Přepíše poslední export firmy mimo akce: stav, na který by test jinak čekal. */
function rewriteMonthlyPack(Company $company, array $values): void
{
    DB::connection(Connections::OWNER)->table('company_exports')->where('company_id', $company->id)->update($values);
}

it('první pracovní den ráno spustí balík za uplynulý měsíc za nejstaršího vlastníka a řemeslník se to dozví, vše jednou', function () {
    $this->travel(1)->minutes();
    Proposals::tradesman($this->company);
    AccountantPacks::cost($this->company);

    monthlyPackAt();

    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'preparing']]);
    $export = CompanyContext::run($this->company->id, fn () => CompanyExport::query()->sole());
    expect($export->requested_by)->toBe($this->owner);
    Queue::assertPushedOn('exports', BuildExport::class, fn (BuildExport $job) => $job->companyId === $this->company->id && $job->exportId === $export->id);

    AccountantPacks::build($this->company, $export->id);
    monthlyPackAt('2026-11-02 07:00Z');

    $notices = CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('subject_type', 'company_export')->pluck('subject_id')->all());
    expect($notices)->toBe([$export->id])
        ->and(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'ready']]);
    Queue::assertPushed(BuildExport::class, 1);
});

it('před poradou prvního pracovního dne, v noci ani po 14. dni nic nespustí', function (string $instant) {
    AccountantPacks::cost($this->company);

    monthlyPackAt($instant);

    expect(monthlyPacks($this->company))->toBe([]);
})->with([
    'minuta před sedmou' => ['2026-11-02 05:59Z'],
    'neděle prvního' => ['2026-11-01 06:00Z'],
    've 22:00 po výpadku' => ['2026-11-02 21:00Z'],
    'v noci po výpadku' => ['2026-11-03 04:00Z'],
    '14. ve 22:00' => ['2026-11-14 21:00Z'],
    'patnáctého' => ['2026-11-15 06:00Z'],
    'poslední den měsíce ráno' => ['2026-10-31 06:00Z'],
]);

it('když plánovač v sedm neběžel, balík spustí nejbližší další běh do 14. dne', function (string $instant) {
    AccountantPacks::cost($this->company);

    monthlyPackAt($instant);

    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'preparing']]);
})->with(['večer' => ['2026-11-02 19:00Z'], 'výpadek celý den' => ['2026-11-03 06:00Z'], '14. ve 21:59' => ['2026-11-14 20:59Z']]);

it('ráno i měsíc jsou v pásmu firmy', function () {
    // V Aucklandu (UTC+13) je 2. 11. sedm ráno už 1. 11. v 18:00 UTC.
    $auckland = Companies::create('Novák instalace');
    Proposals::tradesman($auckland);
    Rules::activity($auckland, true);
    DB::connection(Connections::OWNER)->table('companies')->where('id', $auckland->id)->update(['timezone' => 'Pacific/Auckland']);
    AccountantPacks::cost($auckland);
    AccountantPacks::cost($this->company);

    monthlyPackAt('2026-11-01 17:59Z');
    expect(monthlyPacks($auckland))->toBe([]);

    monthlyPackAt('2026-11-01 18:00Z');
    expect(monthlyPacks($auckland))->toBe([['accountant_pack', '2026-10-01', 'preparing']])
        ->and(monthlyPacks($this->company))->toBe([]);
});

it('měsíc bez dokladů i nákladů balík nemá a chyba to není', function () {
    AccountantPacks::cost($this->company, '2026-09-15');
    $this->travelTo(CarbonImmutable::parse(MONTH_OPENING));
    AccountantPacks::cost($this->company, '2026-11-01');

    monthlyPackAt();

    expect(monthlyPacks($this->company))->toBe([]);
});

it('balík, který vznikl až po konci měsíce, platí a nový nevznikne', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-01 05:00Z'));
    AccountantPacks::ready($this->company);

    monthlyPackAt();

    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'ready']]);
});

it('balík, který se právě skládá, podruhé nevznikne', function () {
    AccountantPacks::ready($this->company);
    rewriteMonthlyPack($this->company, ['state' => 'preparing', 'ready_at' => null, 'expires_at' => null, 'created_at' => '2026-11-02 05:30Z', 'started_at' => '2026-11-02 05:30Z']);

    monthlyPackAt();

    expect(monthlyPacks($this->company))->toHaveCount(1);
});

it('neposlaný balík z doby před koncem měsíce nahradí balík za celý měsíc', function (string $made) {
    $this->travelTo(CarbonImmutable::parse($made));
    AccountantPacks::ready($this->company);

    monthlyPackAt();

    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'ready'], ['accountant_pack', '2026-10-01', 'preparing']]);
})->with([
    'dávno po platnosti' => ['2026-10-05 10:00Z'],
    'ještě jde poslat' => ['2026-10-31 20:00Z'],
]);

it('balík z doby před koncem měsíce už účetní odešel: když něco přibylo, nový vznikne a karta řekne, že nahrazuje odeslané', function () {
    $accountant = AccountantPacks::accountant($this->company);
    $export = AccountantPacks::ready($this->company);
    AccountantPacks::send($this->company, $accountant, $export);

    $this->travelTo(CarbonImmutable::parse('2026-10-25 10:00Z'));
    AccountantPacks::cost($this->company, '2026-10-25');
    monthlyPackAt();
    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'ready'], ['accountant_pack', '2026-10-01', 'preparing']]);

    $new = CompanyContext::run($this->company->id, fn () => CompanyExport::query()->where('state', CompanyExport::PREPARING)->sole()->id);
    AccountantPacks::build($this->company, $new);
    $notice = fn (string $pack): string => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('subject_id', $pack)->value('payload->text'));
    expect($notice($new))->toBe('Poslat balík pro účetní za říjen 2026 na jana@ucto.cz (Jana Účetní)? Odkaz v e-mailu bude platit 14 dní. Podklady za tenhle měsíc už účetní jednou odešly, tyhle je nahrazují.')
        ->and($notice(AccountantPacks::ready($this->company, '2026-09-01')))->toBe('Poslat balík pro účetní za září 2026 na jana@ucto.cz (Jana Účetní)? Odkaz v e-mailu bude platit 14 dní.');
});

it('odeslaný balík z neúplného měsíce platí, i když vznikl novější neposlaný a nic nepřibylo', function () {
    AccountantPacks::send($this->company, AccountantPacks::accountant($this->company), AccountantPacks::ready($this->company));
    $this->travelTo(CarbonImmutable::parse('2026-10-25 10:00Z'));
    AccountantPacks::pack($this->company, '2026-10-01');

    monthlyPackAt();

    expect(monthlyPacks($this->company))->toBe(array_fill(0, 2, ['accountant_pack', '2026-10-01', 'ready']));
});

it('balík jiného měsíce ani export všech dat měsíc nezabírá', function (?string $month, string $kind) {
    AccountantPacks::ready($this->company, $month, $kind);
    AccountantPacks::cost($this->company);

    monthlyPackAt();

    expect(monthlyPacks($this->company))->toBe([[$kind, $month, 'ready'], ['accountant_pack', '2026-10-01', 'preparing']]);
})->with([
    'balík za září' => ['2026-09-01', 'accountant_pack'],
    'export všech dat' => [null, 'company_data'],
]);

it('neúspěšný nebo zaseknutý balík z dřívějška měsíc nezabírá, ani když vznikl až po jeho konci', function (string $state, string $made) {
    $this->travelTo(CarbonImmutable::parse($made));
    AccountantPacks::ready($this->company);
    rewriteMonthlyPack($this->company, ['state' => $state, 'ready_at' => null, 'expires_at' => null]);

    monthlyPackAt();

    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'failed'], ['accountant_pack', '2026-10-01', 'preparing']]);
})->with(['failed', 'preparing'])->with(['v říjnu' => '2026-10-20 10:00Z', '1. 11. po půlnoci' => '2026-10-31 23:30Z']);

it('balík, který se ráno nepodařilo složit, další běh téhož dne nezkouší znovu', function () {
    AccountantPacks::cost($this->company);
    monthlyPackAt();
    rewriteMonthlyPack($this->company, ['state' => 'failed']);

    monthlyPackAt('2026-11-02 07:00Z');

    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'failed']]);
});

it('v úsporném režimu balík vznikne taky', function () {
    AccountantPacks::cost($this->company);
    CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    expect(Companies::find($this->company->id)->mode)->toBe(CompanyMode::Reduced);

    monthlyPackAt();

    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'preparing']]);
});

it('firma bez vlastníka čeká a selhání jedné firmy ostatní nezastaví; spadlý běh se zkusí za čtvrt hodiny', function () {
    $ownerless = Companies::create('Bez vlastníka');
    Rules::activity($ownerless, true);
    $other = Companies::create('Novák instalace');
    $owners = [$this->owner, Proposals::tradesman($other)];
    Rules::activity($other, true);
    AccountantPacks::cost($this->company);
    AccountantPacks::cost($other);
    app(EventConsumers::class)->run();
    Exceptions::fake();
    $broken = false;
    DB::listen(function (QueryExecuted $query) use (&$broken): void {
        if (! $broken && str_starts_with($query->sql, 'insert into "company_exports"')) {
            $broken = true;
            throw new RuntimeException('Databáze neodpovídá.');
        }
    });

    $this->travelTo(CarbonImmutable::parse(MONTH_OPENING));
    $this->artisan('activities:run-due')->assertFailed();

    Exceptions::assertReported(fn (RuntimeException $error) => $error->getMessage() === 'Databáze neodpovídá.');
    expect([...monthlyPacks($this->company), ...monthlyPacks($other)])->toBe([['accountant_pack', '2026-10-01', 'preparing']])
        ->and(monthlyPackPlanned($ownerless))->toBe(['2026-10-01', '2026-11-02T07:15:00+01:00']);

    // Spadlý běh měsíc nevyhodnotil: dožene ho další, i když firmě mezitím zbyl jiný vlastník.
    $this->travel(1)->minutes();
    foreach ([$this->company, $other] as $company) {
        Proposals::tradesman($company);
    }
    DB::connection(Connections::OWNER)->table('memberships')->whereIn('user_id', $owners)->update(['state' => 'erased']);
    monthlyPackAt('2026-11-02 06:15Z');
    expect([monthlyPacks($this->company), monthlyPacks($other)])->toBe(array_fill(0, 2, [['accountant_pack', '2026-10-01', 'preparing']]));
});

it('kterým dnem a kdy se balík spustí, říká pracovní doba firmy, svátky a čas porady', function (Closure $prepare, string $month, string $before, string $at) {
    $this->travelTo(CarbonImmutable::parse("{$month}-20 10:00Z"));
    AccountantPacks::cost($this->company, "{$month}-02");
    $prepare($this->company);

    monthlyPackAt($before);
    expect(monthlyPacks($this->company))->toBe([]);

    monthlyPackAt($at);
    expect(monthlyPacks($this->company))->toBe([['accountant_pack', "{$month}-01", 'preparing']]);
})->with([
    'porada v 8:15' => [fn (Company $company) => monthlyPackBriefing($company, '08:15'), '2026-10', '2026-11-02 07:14Z', '2026-11-02 07:15Z'],
    'porada v 5:30' => [fn (Company $company) => monthlyPackBriefing($company, '05:30'), '2026-10', '2026-11-02 04:29Z', '2026-11-02 04:30Z'],
    'porada v 19:00' => [fn (Company $company) => monthlyPackBriefing($company, '19:00'), '2026-10', '2026-11-02 17:59Z', '2026-11-02 18:00Z'],
    'porada v 19:15' => [fn (Company $company) => monthlyPackBriefing($company, '19:15'), '2026-10', '2026-11-02 18:14Z', '2026-11-02 18:15Z'],
    'porada ve 20:00' => [fn (Company $company) => monthlyPackBriefing($company, '20:00'), '2026-10', '2026-11-02 18:59Z', '2026-11-02 19:00Z'],
    'porada ve 23:30 platí ve svém čase' => [fn (Company $company) => monthlyPackBriefing($company, '23:30'), '2026-10', '2026-11-02 22:29Z', '2026-11-02 22:30Z'],
    'první pracovní den až 15. května: jen soboty, 1. a 8. svátek' => [fn (Company $company) => monthlyPackWeek($company, [6]), '2027-04', '2027-05-15 04:59Z', '2027-05-15 05:00Z'],
    'tentýž den s poradou ve 23:30' => [function (Company $company) {
        monthlyPackWeek($company, [6]);
        monthlyPackBriefing($company, '23:30');
    }, '2027-04', '2027-05-15 21:29Z', '2027-05-15 21:30Z'],
    'letní čas: sedm ráno je 05:00 UTC' => [fn () => null, '2027-03', '2027-04-01 04:59Z', '2027-04-01 05:00Z'],
    'Nový rok v pátek: až pondělí 4. 1.' => [fn () => null, '2026-12', '2027-01-01 06:00Z', '2027-01-04 06:00Z'],
    'firma jen na pátky a 1. 1. je svátek: 8. 1.' => [fn (Company $company) => monthlyPackWeek($company, [5]), '2026-12', '2027-01-07 06:00Z', '2027-01-08 06:00Z'],
    'firma pracuje i v neděli' => [fn (Company $company) => monthlyPackWeek($company, [1, 2, 3, 4, 5, 6, 7]), '2026-10', '2026-11-01 05:00Z', '2026-11-01 06:00Z'],
    'firma bez pracovního dne: prvního' => [fn (Company $company) => monthlyPackWeek($company, []), '2026-10', '2026-11-01 05:00Z', '2026-11-01 06:00Z'],
]);

it('činnost vypnutá nebo bez dohody: nic se neskládá', function (Closure $agreement) {
    $company = Companies::create('Novák instalace');
    Proposals::tradesman($company);
    $agreement($company);
    AccountantPacks::cost($company);

    monthlyPackAt();

    expect(monthlyPacks($company))->toBe([]);
})->with([
    'vypnutá' => [fn (Company $company) => Rules::activity($company, false)],
    'bez dohody' => [fn () => null],
]);

it('měsíc se firmě vyhodnotí jednou: co přibude potom, nový balík nevyvolá, ani když se změní vlastník', function (Closure $prepare, array $packs) {
    $this->travel(1)->minutes();
    $second = Proposals::tradesman($this->company);
    $prepare($this->company);
    monthlyPackAt();
    $evaluated = monthlyPackPlanned($this->company);

    DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $this->owner)->update(['state' => 'erased']);
    AccountantPacks::cost($this->company, '2026-10-30');
    ActivityRuns::plan($this->company);
    monthlyPackAt('2026-11-03 06:00Z');

    expect(CompanyContext::run($this->company->id, fn () => Membership::eldestOwner($this->company->id)))->toBe($second)
        ->and($evaluated)->toBe(['2026-11-01', '2026-12-01T07:00:00+01:00'])
        ->and(monthlyPackPlanned($this->company))->toBe($evaluated)
        ->and(monthlyPacks($this->company))->toBe($packs);
})->with([
    'spuštěný balík' => [fn (Company $company) => AccountantPacks::cost($company), [['accountant_pack', '2026-10-01', 'preparing']]],
    'není co balit' => [fn () => null, []],
    'platný balík si nechal složit řemeslník' => [function (Company $company) {
        test()->travelTo(CarbonImmutable::parse('2026-11-01 05:00Z'));
        AccountantPacks::ready($company);
    }, [['accountant_pack', '2026-10-01', 'ready']]],
]);

it('vyřízený je jen měsíc, ve kterém není co balit: jiné odmítnutí firmu na měsíc nevyřadí', function (string $month, string $code, string $planned) {
    $result = CompanyActions::run($this->company, new StartExport(AccountantPack::NAME, LocalDate::fromString($month), selfStarted: true), 'monthly_pack:2026-10-01', Rules::tradesman($this->company));
    $this->travelTo(CarbonImmutable::parse(MONTH_OPENING));
    ActivityRuns::plan($this->company);

    expect([$result->ok(), $result->data['code'] ?? null])->toBe([false, $code])
        ->and(monthlyPackPlanned($this->company)[0] ?? null)->toBe($planned);
})->with([
    'není co balit' => ['2026-10-01', 'empty_month', '2026-11-01'],
    'budoucí měsíc' => ['2026-12-01', 'future_month', '2026-10-01'],
]);

it('řemeslník si o balík řekl, dokud ho Bára skládala: měsíc zůstává vyřízený', function () {
    AccountantPacks::cost($this->company);
    monthlyPackAt();
    CompanyActions::run($this->company, new StartExport(AccountantPack::NAME, LocalDate::fromString('2026-10-01')), actor: Rules::tradesman($this->company));
    ActivityRuns::plan($this->company);

    expect(CompanyContext::run($this->company->id, fn () => CompanyExport::query()->sole()->self_started))->toBeFalse()
        ->and(monthlyPackPlanned($this->company)[0] ?? null)->toBe('2026-11-01');
});

it('první pracovní den až 15.: dožene se týž den, po půlnoci už ne', function (string $at, bool $packed) {
    $this->travelTo(CarbonImmutable::parse('2027-04-20 10:00Z'));
    AccountantPacks::cost($this->company, '2027-04-02');
    monthlyPackWeek($this->company, [6]);

    monthlyPackAt($at);

    expect(monthlyPacks($this->company))->toHaveCount($packed ? 1 : 0);
})->with(['15. ve 21:59' => ['2027-05-15 19:59Z', true], '15. ve 22:00' => ['2027-05-15 20:00Z', false], '16. v 6:00' => ['2027-05-16 04:00Z', false], '16. v 7:00' => ['2027-05-16 05:00Z', false]]);

it('později zapnutá činnost balík složí hned, po 14. dni už ne', function (string $day, bool $packed) {
    $this->travel(1)->minutes();
    Rules::activity($this->company, false);
    AccountantPacks::cost($this->company);
    monthlyPackAt();
    monthlyPackAt("2026-11-{$day} 12:30Z");
    Rules::activity($this->company, true);

    monthlyPackAt("2026-11-{$day} 13:00Z");

    expect(monthlyPacks($this->company))->toBe($packed ? [['accountant_pack', '2026-10-01', 'preparing']] : []);
})->with(['5.' => ['05', true], '15.' => ['15', false]]);

it('činnost zapnutá pozdě večer počká na ranní poradu, 14. už propadne', function (string $on, array $planned) {
    $this->travel(1)->minutes();
    Rules::activity($this->company, false);
    AccountantPacks::cost($this->company);
    $this->travelTo(CarbonImmutable::parse($on));
    Rules::activity($this->company, true);

    ActivityRuns::minute();

    expect(monthlyPacks($this->company))->toBe([])
        ->and(monthlyPackPlanned($this->company))->toBe($planned);
})->with([
    '5. ve 23:00' => ['2026-11-05 22:00Z', ['2026-10-01', '2026-11-06T07:00:00+01:00']],
    '5. ve 3:00' => ['2026-11-05 02:00Z', ['2026-10-01', '2026-11-05T07:00:00+01:00']],
    '14. ve 23:00' => ['2026-11-14 22:00Z', ['2026-11-01', '2026-12-01T07:00:00+01:00']],
]);

it('porada dohodnutá na noc balík pustí ve svém čase i po výpadku týž večer; brzká ranní pozdní večer nepovolí', function (string $morning, string $at, bool $packed) {
    AccountantPacks::cost($this->company);
    monthlyPackBriefing($this->company, $morning);

    monthlyPackAt($at);

    expect(monthlyPacks($this->company))->toHaveCount($packed ? 1 : 0);
})->with([
    'porada ve 23:30, plánovač ve 23:50' => ['23:30', '2026-11-02 22:50Z', true],
    'porada v 5:30, plánovač v 5:30' => ['05:30', '2026-11-02 04:30Z', true],
    'porada v 5:30, plánovač ve 23:00' => ['05:30', '2026-11-02 22:00Z', false],
]);
