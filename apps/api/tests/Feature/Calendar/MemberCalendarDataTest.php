<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;

it('čas člena patří jeho členství ve stejné firmě, jiná firma ho nevidí ani na něj neodkáže', function (string $table, array $data) {
    [$first, $second] = Companies::two();
    $user = Companies::memberOfBoth($first, $second);
    $firstId = Companies::membershipId($first, $user);
    $secondId = Companies::membershipId($second, $user);
    $record = ['id' => (string) Str::uuid7(), 'company_id' => $first->id, 'membership_id' => $firstId, ...$data];

    expect($firstId)->not->toBe($secondId);
    app(Actions::class)->run(Actor::system($first->id), new InsertRow($table, $record));
    expect(CompanyContext::run($first->id, fn () => DB::table($table)->where('id', $record['id'])->value('membership_id')))->toBe($firstId)
        ->and(CompanyContext::run($second->id, fn () => DB::table($table)->where('id', $record['id'])->exists()))->toBeFalse();
    $record['id'] = (string) Str::uuid7();
    $record['membership_id'] = $secondId;
    expect(fn () => app(Actions::class)->run(Actor::system($first->id), new InsertRow($table, $record)))
        ->toThrow(QueryException::class, 'foreign key');
})->with([
    'obsazeno' => ['busy_times', ['source' => 'said', 'during' => '[2026-11-02 08:00:00+00,2026-11-02 09:00:00+00)']],
    'nepřítomnost' => ['absences', ['state' => 'active', 'during' => '[2026-11-02,2026-11-07)']],
]);

it('databáze odmítne neplatné obsazení nebo nepřítomnost člena', function (string $table, array $data) {
    [$company] = Companies::two();
    $user = Companies::user();
    $membership = Companies::addMember($company, $user);
    $record = ['id' => (string) Str::uuid7(), 'company_id' => $company->id, 'membership_id' => $membership, ...$data];

    expect(fn () => app(Actions::class)->run(Actor::system($company->id), new InsertRow($table, $record)))
        ->toThrow(QueryException::class, 'check constraint');
})->with([
    'nepřítomnost do nekonečna' => ['absences', ['state' => 'active', 'during' => '[2026-11-02,infinity)']],
    'nepřítomnost od minus nekonečna' => ['absences', ['state' => 'active', 'during' => '[-infinity,2026-11-07)']],
    'obsazení do nekonečna' => ['busy_times', ['source' => 'said', 'during' => '[2026-11-02 08:00:00+00,infinity)']],
    'obsazení od minus nekonečna' => ['busy_times', ['source' => 'said', 'during' => '[-infinity,2026-11-02 09:00:00+00)']],
    'obsazení bez konce' => ['busy_times', ['source' => 'said', 'during' => '[2026-11-02 08:00:00+00,)']],
    'obsazení bez začátku' => ['busy_times', ['source' => 'said', 'during' => '(,2026-11-02 09:00:00+00)']],
    'obsazení s otevřeným začátkem' => ['busy_times', ['source' => 'said', 'during' => '(2026-11-02 08:00:00+00,2026-11-02 09:00:00+00)']],
    'obsazení s uzavřeným koncem' => ['busy_times', ['source' => 'said', 'during' => '[2026-11-02 08:00:00+00,2026-11-02 09:00:00+00]']],
    'prázdné obsazení' => ['busy_times', ['source' => 'said', 'during' => '[2026-11-02 08:00:00+00,2026-11-02 08:00:00+00)']],
    'neplatný zdroj' => ['busy_times', ['source' => 'google', 'during' => '[2026-11-02 08:00:00+00,2026-11-02 09:00:00+00)']],
    'nepřítomnost bez konce' => ['absences', ['state' => 'active', 'during' => '[2026-11-02,)']],
    'nepřítomnost bez začátku' => ['absences', ['state' => 'active', 'during' => '(,2026-11-07)']],
    'prázdná nepřítomnost' => ['absences', ['state' => 'active', 'during' => 'empty']],
    'neplatný stav' => ['absences', ['state' => 'paused', 'during' => '[2026-11-02,2026-11-07)']],
    'nulová verze' => ['absences', ['state' => 'active', 'during' => '[2026-11-02,2026-11-07)', 'version' => 0]],
]);

it('den návratu se odvodí z konce nepřítomnosti', function () {
    [$company] = Companies::two();
    $membership = Companies::addMember($company, Companies::user());
    $id = (string) Str::uuid7();
    app(Actions::class)->run(Actor::system($company->id), new InsertRow('absences', [
        'id' => $id, 'company_id' => $company->id, 'membership_id' => $membership,
        'state' => 'active', 'during' => '[2026-11-02,2026-11-07)',
    ]));

    expect(CompanyContext::run($company->id, fn () => DB::table('absences')->where('id', $id)->value('return_date')))->toBe('2026-11-07');
});
