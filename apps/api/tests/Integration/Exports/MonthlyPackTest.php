<?php

use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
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
    DB::connection(Connections::OWNER)->table('calendar_settings')->updateOrInsert(['company_id' => $company->id], [
        'id' => (string) Str::uuid7(), 'survey_minutes' => 60, 'working_hours' => json_encode((object) array_fill_keys($days, [['08:00', '16:00']])), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** Plánovač v okamžiku `$instant`. */
function monthlyPackAt(string $instant = MONTH_OPENING, int $limit = 500): void
{
    test()->travelTo(CarbonImmutable::parse($instant));
    test()->artisan('exports:monthly-pack', ['--limit' => $limit])->assertSuccessful();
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

it('mimo první pracovní den měsíce nic nespustí', function (string $instant) {
    AccountantPacks::cost($this->company);

    monthlyPackAt($instant);

    expect(monthlyPacks($this->company))->toBe([]);
})->with([
    'minuta před sedmou' => ['2026-11-02 05:59Z'],
    'osm večer' => ['2026-11-02 19:00Z'],
    'neděle prvního' => ['2026-11-01 06:00Z'],
    'druhý pracovní den ráno' => ['2026-11-03 06:00Z'],
    'poslední den měsíce ráno' => ['2026-10-31 06:00Z'],
]);

it('když plánovač v sedm neběžel, balík spustí pozdější běh téhož dne', function () {
    AccountantPacks::cost($this->company);

    monthlyPackAt('2026-11-02 18:59Z');

    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'preparing']]);
});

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

it('balík z doby před koncem měsíce už účetní odešel: nový vznikne, jen když něco přibylo, a karta řekne, že nahrazuje odeslané', function () {
    $accountant = AccountantPacks::accountant($this->company);
    $export = AccountantPacks::ready($this->company);
    AccountantPacks::send($this->company, $accountant, $export);

    monthlyPackAt();
    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'ready']]);

    AccountantPacks::cost($this->company, '2026-10-25');
    monthlyPackAt('2026-11-02 07:00Z');
    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'ready'], ['accountant_pack', '2026-10-01', 'preparing']]);

    $new = CompanyContext::run($this->company->id, fn () => CompanyExport::query()->where('state', CompanyExport::PREPARING)->sole()->id);
    AccountantPacks::build($this->company, $new);
    $notice = fn (string $pack): string => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('subject_id', $pack)->value('payload->text'));
    expect($notice($new))->toBe('Poslat balík pro účetní za říjen 2026 na jana@ucto.cz (Jana Účetní)? Odkaz v e-mailu bude platit 14 dní. Podklady za tenhle měsíc už účetní jednou odešly, tyhle je nahrazují.')
        ->and($notice(AccountantPacks::ready($this->company, '2026-09-01')))->toBe('Balík pro účetní za září 2026 je připravený. Když mi řekneš, pošlu ho účetní.');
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

it('firma bez vlastníka se přeskočí a selhání jedné firmy ostatní nezastaví, ani v jiné dávce', function () {
    Rules::activity(Companies::create('Bez vlastníka'), true);
    $other = Companies::create('Novák instalace');
    Proposals::tradesman($other);
    Rules::activity($other, true);
    AccountantPacks::cost($this->company);
    AccountantPacks::cost($other);
    Exceptions::fake();
    $broken = false;
    DB::listen(function (QueryExecuted $query) use (&$broken): void {
        if (! $broken && str_starts_with($query->sql, 'insert into "company_exports"')) {
            $broken = true;
            throw new RuntimeException('Databáze neodpovídá.');
        }
    });

    $this->travelTo(CarbonImmutable::parse(MONTH_OPENING));
    $this->artisan('exports:monthly-pack', ['--limit' => 1])->assertFailed();

    Exceptions::assertReportedCount(1);
    expect([...monthlyPacks($this->company), ...monthlyPacks($other)])->toBe([['accountant_pack', '2026-10-01', 'preparing']]);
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
    'porada v 8:15' => [fn (Company $company) => Rules::id(Rules::agree($company, 'briefing_time', 'company', null, Rules::COMPOSED, ['morning' => '08:15', 'evening' => '18:00'])), '2026-10', '2026-11-02 07:00Z', '2026-11-02 08:00Z'],
    'porada v 5:30: v noci ne' => [fn (Company $company) => Rules::id(Rules::agree($company, 'briefing_time', 'company', null, Rules::COMPOSED, ['morning' => '05:30', 'evening' => '18:00'])), '2026-10', '2026-11-02 04:59Z', '2026-11-02 05:00Z'],
    'Nový rok v pátek: až pondělí 4. 1.' => [fn () => null, '2026-12', '2027-01-01 06:00Z', '2027-01-04 06:00Z'],
    'firma jen na pátky a 1. 1. je svátek: 8. 1.' => [fn (Company $company) => monthlyPackWeek($company, [5]), '2026-12', '2027-01-01 06:00Z', '2027-01-08 06:00Z'],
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

it('plánovač příkaz pouští každou hodinu, protože ráno má každé pásmo jindy', function () {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event) => str_contains((string) $event->command, 'exports:monthly-pack')));

    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('0 * * * *');
});
