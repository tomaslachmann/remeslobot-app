<?php

use App\Domain\Assistant\Modes\Watcher\Decisions\Silence\SilenceByCueKind;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

uses(CleanDatabase::class);

/*
 * Metrika mlčení Hlídače (#1138): podíl tahů, které skončily `stay_silent`, po druhu podnětu.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | 2 tahy z události, jeden mlčí | event: 2 tahy, 1 mlčení, 50 % |
 * | tah z poradního času, nemlčí | clock: 1 tah, 0 mlčení |
 * | rozhodnutí starší než okno | nepočítá se |
 * | rozhodnutí bez podnětu tahu | nepočítá se |
 */

function silenceTurn(string $companyId, string $cueKind, string $decision, string $day = '2026-11-18', string $reason = 'nothing_new'): void
{
    $turn = (string) Str::uuid7();
    $subject = (string) Str::uuid7();
    $db = DB::connection(Connections::OWNER);
    $db->table('assistant_cues')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $companyId, 'subject_type' => 'room', 'subject_id' => $subject,
        'kind' => $cueKind, 'source_ref' => (string) Str::uuid7(), 'due_at' => "{$day} 10:00:00+00", 'status' => 'thought',
        'turn_id' => $turn, 'local_date' => $day,
    ]);
    silenceDecision($companyId, $turn, $subject, $decision, $day, $reason);
}

function silenceDecision(string $companyId, string $turn, string $subject, string $decision, string $day, string $reason = 'nothing_new'): void
{
    DB::connection(Connections::OWNER)->table('assistant_decisions')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $companyId, 'turn_id' => $turn, 'subject_type' => 'room', 'subject_id' => $subject,
        'kind' => $decision, 'reason' => $reason, 'revisit_at' => $decision === 'revisit' ? "{$day} 12:00:00+00" : null, 'local_date' => $day,
    ]);
}

it('spočítá podíl mlčení po druhu podnětu', function () {
    $company = Companies::create('Hájek podlahy');
    silenceTurn($company->id, 'event', 'silent');
    silenceTurn($company->id, 'event', 'acted');
    silenceTurn($company->id, 'clock', 'revisit');

    expect(SilenceByCueKind::since('2026-11-01'))->toBe([
        ['cue_kind' => 'clock', 'turns' => 1, 'silent' => 0, 'no_decision' => 0, 'share' => 0.0],
        ['cue_kind' => 'event', 'turns' => 2, 'silent' => 1, 'no_decision' => 0, 'share' => 0.5],
    ]);
});

it('nepočítá rozhodnutí před oknem ani tahy bez podnětu', function () {
    $company = Companies::create('Hájek podlahy');
    silenceTurn($company->id, 'event', 'silent', '2026-10-01');
    silenceDecision($company->id, (string) Str::uuid7(), (string) Str::uuid7(), 'silent', '2026-11-18');

    expect(SilenceByCueKind::since('2026-11-01'))->toBe([]);
});

it('příkaz vypíše tabulku s podílem', function () {
    $company = Companies::create('Hájek podlahy');
    silenceTurn($company->id, 'event', 'silent', now()->toDateString());

    $this->artisan('assistant:silence', ['--days' => 7])
        ->expectsTable(['Druh podnětu', 'Tahy', 'Mlčení', 'Bez rozhodnutí', 'Podíl mlčení'], [['event', 1, 1, 0, '100.0 %']])
        ->assertSuccessful();
});

it('technické no_decision počítá zvlášť, mlčení z úsudku do podílu nepatří', function () {
    $company = Companies::create('Hájek podlahy');
    silenceTurn($company->id, 'event', 'silent');
    silenceTurn($company->id, 'event', 'silent', '2026-11-18', 'no_decision');

    expect(SilenceByCueKind::since('2026-11-01'))->toBe([
        ['cue_kind' => 'event', 'turns' => 2, 'silent' => 1, 'no_decision' => 1, 'share' => 0.5],
    ]);
});

it('tah s podněty dvou druhů se počítá u obou druhů', function () {
    $company = Companies::create('Hájek podlahy');
    silenceTurn($company->id, 'event', 'silent');
    $turn = DB::connection(Connections::OWNER)->table('assistant_decisions')->value('turn_id');
    DB::connection(Connections::OWNER)->table('assistant_cues')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'subject_type' => 'room', 'subject_id' => (string) Str::uuid7(),
        'kind' => 'timer', 'source_ref' => (string) Str::uuid7(), 'due_at' => '2026-11-18 10:00:00+00', 'status' => 'thought',
        'turn_id' => $turn, 'local_date' => '2026-11-18',
    ]);

    expect(array_column(SilenceByCueKind::since('2026-11-01'), 'turns', 'cue_kind'))->toBe(['event' => 1, 'timer' => 1]);
});

it('funkce vrací jen agregát, bez firmy a subjektů', function () {
    $company = Companies::create('Hájek podlahy');
    silenceTurn($company->id, 'event', 'silent');

    $row = (array) DB::selectOne('select * from assistant_silence_by_cue_kind(?)', ['2026-11-01']);

    expect(array_keys($row))->toBe(['cue_kind', 'turns', 'silent', 'no_decision']);
});
