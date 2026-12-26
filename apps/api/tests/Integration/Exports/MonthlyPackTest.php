<?php

use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Proposals\Commands\SendAccountantPack\SendAccountantPackCommand;
use App\Domain\Proposals\Subjects\Export\ExportSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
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
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Proposals;

/*
 * Měsíční balík pro účetní (#1625): první den měsíce ráno v pásmu firmy se spustí balík za uplynulý měsíc, jednou.
 * V listopadu je Praha UTC+1, sedm ráno je tedy 06:00 UTC.
 */

uses(CleanDatabase::class);

const MONTH_OPENING = '2026-11-01 06:00Z';

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/monthly-pack-'.Str::uuid7()]);
    Queue::fake([BuildExport::class]);
    $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00Z'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Proposals::tradesman($this->company);
});

afterEach(fn () => File::deleteDirectory(config('files.root')));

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

it('prvního ráno spustí balík za uplynulý měsíc za nejstaršího vlastníka a řemeslník dostane stávající oznámení, vše jednou', function () {
    $this->travel(1)->minutes();
    Proposals::tradesman($this->company);
    AccountantPacks::cost($this->company);

    monthlyPackAt();

    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'preparing']]);
    $export = CompanyContext::run($this->company->id, fn () => CompanyExport::query()->sole());
    expect($export->requested_by)->toBe($this->owner);
    Queue::assertPushedOn('exports', BuildExport::class, fn (BuildExport $job) => $job->companyId === $this->company->id && $job->exportId === $export->id);

    AccountantPacks::build($this->company, $export->id);
    monthlyPackAt('2026-11-01 07:00Z');

    $notices = CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('subject_type', 'company_export')->pluck('subject_id')->all());
    expect($notices)->toBe([$export->id])
        ->and(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'ready']]);
    Queue::assertPushed(BuildExport::class, 1);
});

it('mimo první ráno měsíce nic nespustí', function (string $instant) {
    AccountantPacks::cost($this->company);

    monthlyPackAt($instant);

    expect(monthlyPacks($this->company))->toBe([]);
})->with([
    'minuta před sedmou' => ['2026-11-01 05:59Z'],
    'poledne' => ['2026-11-01 11:00Z'],
    'druhý den ráno' => ['2026-11-02 06:00Z'],
    'poslední den měsíce ráno' => ['2026-10-31 06:00Z'],
]);

it('když plánovač v sedm neběžel, balík spustí pozdější běh téhož rána', function () {
    AccountantPacks::cost($this->company);

    monthlyPackAt('2026-11-01 10:59Z');

    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'preparing']]);
});

it('ráno i měsíc jsou v pásmu firmy', function () {
    // V Aucklandu (UTC+13) je 1. 11. sedm ráno už 31. 10. v 18:00 UTC.
    $auckland = Companies::create('Novák instalace');
    Proposals::tradesman($auckland);
    DB::connection(Connections::OWNER)->table('companies')->where('id', $auckland->id)->update(['timezone' => 'Pacific/Auckland']);
    AccountantPacks::cost($auckland);
    AccountantPacks::cost($this->company);

    monthlyPackAt('2026-10-31 17:59Z');
    expect(monthlyPacks($auckland))->toBe([]);

    monthlyPackAt('2026-10-31 18:00Z');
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
    rewriteMonthlyPack($this->company, ['state' => 'preparing', 'ready_at' => null, 'expires_at' => null, 'created_at' => '2026-11-01 05:30Z', 'started_at' => '2026-11-01 05:30Z']);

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

it('balík z doby před koncem měsíce už účetní odešel: nový vznikne, jen když něco přibylo, a oznámení řekne, že část už odešla', function () {
    $accountant = AccountantPacks::accountant($this->company);
    $export = AccountantPacks::ready($this->company);
    $card = Proposals::raise($this->company, ApprovalType::NAME, [
        'command' => ['type' => SendAccountantPackCommand::NAME, 'input' => ['export_id' => $export, 'person_id' => $accountant, 'email' => 'jana@ucto.cz']],
    ], $export, subjectType: ExportSubject::NAME);
    expect($card->ok())->toBeTrue((string) $card->reason);
    CreditNotes::approveCard($this->company, Proposals::id($card), null);
    expect(CompanyContext::run($this->company->id, fn () => SharePack::messageWith($export)))->not->toBeNull();

    monthlyPackAt();
    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'ready']]);

    AccountantPacks::cost($this->company, '2026-10-25');
    monthlyPackAt('2026-11-01 07:00Z');
    expect(monthlyPacks($this->company))->toBe([['accountant_pack', '2026-10-01', 'ready'], ['accountant_pack', '2026-10-01', 'preparing']]);

    $new = CompanyContext::run($this->company->id, fn () => CompanyExport::query()->where('state', CompanyExport::PREPARING)->sole()->id);
    AccountantPacks::build($this->company, $new);
    $notice = fn (string $pack): string => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('subject_id', $pack)->value('payload->text'));
    expect($notice($new))->toBe('Balík pro účetní za říjen 2026 je připravený. Když mi řekneš, pošlu ho účetní. Část podkladů za tenhle měsíc už účetní odešla dřív.')
        ->and($notice(AccountantPacks::ready($this->company, '2026-09-01')))->toBe('Balík pro účetní za září 2026 je připravený. Když mi řekneš, pošlu ho účetní.');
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

    monthlyPackAt('2026-11-01 07:00Z');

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
    Companies::create('Bez vlastníka');
    $other = Companies::create('Novák instalace');
    Proposals::tradesman($other);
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

it('plánovač příkaz pouští každou hodinu, protože ráno má každé pásmo jindy', function () {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event) => str_contains((string) $event->command, 'exports:monthly-pack')));

    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('0 * * * *');
});
