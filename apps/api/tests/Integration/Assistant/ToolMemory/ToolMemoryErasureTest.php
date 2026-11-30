<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ToolMemory\ToolMemoryErasure;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Plošné smazání paměti nástrojů firmy (#1663, ADR 0040): krok pro výmaz údajů zákazníka (TODO(#296), smlouva bez
 * ověřeného výmazu člověka) a pro „zapomeň“. Maže retenční role, aplikace na tabulce DELETE nemá. Vzor
 * {@see ToolMemoryRetentionTest}.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TimeTravel::to($this, '2026-11-09 10:00'));

afterEach(fn () => Turns::repairInserts());

/** Výsledky všech záznamů firmy `$companyId` pod retenční rolí (obchází RLS). */
function storedResults(string $companyId): array
{
    return DB::connection(Connections::RETENTION)->table('assistant_tool_records')->where('company_id', $companyId)->orderBy('result')->pluck('result')->all();
}

it('smaže paměť nástrojů celé firmy ve všech režimech a rozhovorech a firmu druhou nechá', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(phone: '602999888');
    ToolMemories::earlierTurn($a, AssistantMode::Tradesman, 'message', null, 'list_calendar_entries', 'A řemeslník');
    ToolMemories::earlierTurn($a, AssistantMode::Customer, 'message', null, 'list_calendar_entries', 'A zákazník');
    ToolMemories::earlierTurn($b, AssistantMode::Tradesman, 'message', null, 'list_calendar_entries', 'B řemeslník');

    $deleted = app(ToolMemoryErasure::class)->company($a->company->id);

    expect($deleted)->toBe(2)
        ->and(storedResults($a->company->id))->toBe([])
        ->and(storedResults($b->company->id))->toBe(['B řemeslník']);
});

it('opakované smazání nic nezmění a firma bez paměti nic nesmaže', function () {
    $scene = Appointments::scene();
    ToolMemories::earlierTurn($scene, AssistantMode::Tradesman, 'message', null, 'list_calendar_entries', 'jediný');
    $erasure = app(ToolMemoryErasure::class);

    expect($erasure->company($scene->company->id))->toBe(1)
        ->and($erasure->company($scene->company->id))->toBe(0)
        ->and($erasure->company(Appointments::scene(phone: '602999888')->company->id))->toBe(0);
});

it('aplikační role záznamy mazat nesmí ani ve vlastní firmě, maže jen retenční role', function () {
    $scene = Appointments::scene();
    ToolMemories::earlierTurn($scene, AssistantMode::Tradesman, 'message', null, 'list_calendar_entries', 'zůstane');

    expect(fn () => CompanyContext::run($scene->company->id, fn () => DB::connection(Connections::LOG)->table('assistant_tool_records')->delete(), Connections::LOG))
        ->toThrow(QueryException::class, 'permission denied')
        ->and(storedResults($scene->company->id))->toBe(['zůstane']);
});
