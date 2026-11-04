<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Firmy;

it('čas člena patří jeho členství ve stejné firmě, jiná firma ho nevidí ani na něj neodkáže', function (string $table, array $data) {
    [$first, $second] = Firmy::dve();
    $user = Firmy::user();
    Firmy::clen($first, $user);
    Firmy::clen($second, $user);
    $membership = fn ($company) => CompanyContext::run($company->id, fn () => DB::table('memberships')->where('user_id', $user->id)->value('id'));
    $firstId = $membership($first);
    $secondId = $membership($second);
    $record = ['id' => (string) Str::uuid7(), 'company_id' => $first->id, 'membership_id' => $firstId, ...$data];

    expect($firstId)->not->toBe($secondId);
    app(Actions::class)->run(Actor::system($first->id), new VlozRadek($table, $record));
    expect(CompanyContext::run($first->id, fn () => DB::table($table)->where('id', $record['id'])->value('membership_id')))->toBe($firstId)
        ->and(CompanyContext::run($second->id, fn () => DB::table($table)->where('id', $record['id'])->exists()))->toBeFalse();
    $record['id'] = (string) Str::uuid7();
    $record['membership_id'] = $secondId;
    expect(fn () => app(Actions::class)->run(Actor::system($first->id), new VlozRadek($table, $record)))
        ->toThrow(QueryException::class, 'foreign key');
})->with([
    'obsazeno' => ['busy_times', ['source' => 'said', 'during' => '[2026-11-02 08:00:00+00,2026-11-02 09:00:00+00)']],
    'nepřítomnost' => ['absences', ['state' => 'active', 'during' => '[2026-11-02,2026-11-07)', 'return_date' => '2026-11-07']],
]);

it('databáze odmítne neplatný interval člena', function (string $table, array $data) {
    [$company] = Firmy::dve();
    $user = Firmy::user();
    Firmy::clen($company, $user);
    $membership = CompanyContext::run($company->id, fn () => DB::table('memberships')->where('user_id', $user->id)->value('id'));
    $record = ['id' => (string) Str::uuid7(), 'company_id' => $company->id, 'membership_id' => $membership, ...$data];

    expect(fn () => app(Actions::class)->run(Actor::system($company->id), new VlozRadek($table, $record)))
        ->toThrow(QueryException::class, 'check constraint');
})->with([
    'obsazení bez konce' => ['busy_times', ['source' => 'said', 'during' => '[2026-11-02 08:00:00+00,)']],
    'nepřítomnost s jiným návratem' => ['absences', ['state' => 'active', 'during' => '[2026-11-02,2026-11-07)', 'return_date' => '2026-11-08']],
]);
