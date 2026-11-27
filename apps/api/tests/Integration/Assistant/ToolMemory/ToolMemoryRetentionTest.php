<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Support\Tenancy\Connections;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Retence paměti nástrojů (#1660, ADR 0040): záznam drží databáze 14 dní (336 h), maže ho plánovač pod retenční rolí,
 * která obchází RLS. Vzor {@see ModelCallRetentionTest}.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TimeTravel::to($this, '2026-11-09 10:00'));

afterEach(fn () => Turns::repairInserts());

it('model:prune pod retenční rolí smaže prošlé záznamy napříč firmami a mladší nechá; čas bere z databáze', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(phone: '602999888');
    foreach (['starý A' => $a, 'nový A' => $a, 'starý B' => $b, 'nový B' => $b] as $result => $scene) {
        ToolMemories::earlierTurn($scene, AssistantMode::Tradesman, 'message', null, 'list_calendar_entries', $result);
    }
    // Konec retence určuje databáze; posunout ho jde jen vlastníkem, který obchází RLS.
    DB::connection(Connections::OWNER)->update("update assistant_tool_records set retain_until = now() - interval '1 second' where result like 'starý%'");
    // Hodiny aplikace o rok pozadu: prošlé záznamy pozná jen podle času databáze.
    $this->travelTo(now()->subYear());

    $this->artisan('model:prune', ['--model' => [ToolRecord::class]])->assertSuccessful();

    expect(DB::connection(Connections::RETENTION)->table('assistant_tool_records')->pluck('result')->all())->toEqualCanonicalizing(['nový A', 'nový B']);
});

it('nový záznam drží databáze 336 hodin', function () {
    ToolMemories::earlierTurn(Appointments::scene(), AssistantMode::Tradesman, 'message', null, 'list_calendar_entries', 'nový');

    $left = (float) DB::connection(Connections::RETENTION)->scalar('select extract(epoch from retain_until - clock_timestamp()) from assistant_tool_records');

    expect(abs($left - 336 * 3600))->toBeLessThan(60.0);
});

// Hodinově: záznam zmizí nejvýš hodinu po konci retence.
it('maže záznamy plánovačem každou hodinu', function () {
    $prune = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'model:prune') && str_contains((string) $event->command, 'ToolRecord'));

    expect($prune)->not->toBeNull()
        ->and($prune->expression)->toBe('15 * * * *');
});
