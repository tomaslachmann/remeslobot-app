<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeWorkingHours\ProposeWorkingHoursTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Commands\SetCompanyWorkingHours\SetCompanyWorkingHoursCommand;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Paměť nástrojů u pracovní doby (#1669, rodič #1492): spojení týdne na serveru (#1644) vzniklo jako obchvat chybějící
 * paměti. Bára teď ve druhé zprávě ví, jaký týden poslala v první (vstup volání je v paměti, výsledek s kartou se
 * přehrává jen vstupem), takže opravu jednoho dne pošle jako celý týden. Spojení na serveru zůstává pojistkou, kterou
 * hlídá `ProposeWorkingHoursToolTest`. Odvozený fake: druhá odpověď je funkce, která týden vyčte z bloku paměti
 * v promptu ({@see ToolMemories::remembered()}); bez paměti test spadne. „Teď“ je pondělí 9. 11. 2026 10:00, druhá
 * zpráva přijde v 10:04; scéna má firmu s pracovní dobou po–pá 8–16.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | T1 návrh po–pá 7–16, T2 „v pátek jen do dvanácti“ | model pošle celý týden z paměti s opraveným pátkem; karta T2 nahradí T1 a nese celý týden |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    app()->forgetInstance(TurnTools::class);

    // Dny jako vstup nástroje: den → úseky od–do.
    $this->days = fn (array $days) => ['scope' => 'company', 'days' => array_map(fn (int $day) => ['day' => $day, 'ranges' => array_map(fn (array $range) => ['from' => $range[0], 'to' => $range[1]], $days[$day])], array_keys($days))];
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where(DB::raw("payload->'command'->>'type'"), SetCompanyWorkingHoursCommand::NAME)
        ->orderBy('created_at')->get()->map(fn (object $card) => ['status' => $card->status, 'text' => json_decode($card->payload, true)['text']])->all());
});

afterEach(fn () => Turns::repairInserts());

it('T1 návrh týdne, T2 oprava jednoho dne: model pošle celý týden z paměti a karta nese celý týden', function () {
    $week = fn (string $from) => [1 => [[$from, '16:00']], 2 => [[$from, '16:00']], 3 => [[$from, '16:00']], 4 => [[$from, '16:00']], 5 => [[$from, '16:00']]];
    ToolMemories::say($this->scene, 'Pracuju po–pá od sedmi do čtyř.', Reply::withToolCall(ProposeWorkingHoursTool::NAME, ($this->days)($week('07:00'))));
    TimeTravel::to($this, '2026-11-09 10:04');

    $sent = null;
    ToolMemories::say($this->scene, 'V pátek jen do dvanácti.', function (Prompt $prompt) use (&$sent): Reply {
        $input = ToolMemories::remembered($prompt, ProposeWorkingHoursTool::NAME)['input'];
        $input['days'] = array_map(fn (array $day) => $day['day'] === 5 ? ['day' => 5, 'ranges' => [['from' => '07:00', 'to' => '12:00']]] : $day, $input['days']);
        $sent = $input;

        return Reply::withToolCall(ProposeWorkingHoursTool::NAME, $input);
    });

    expect(array_column($sent['days'], 'day'))->toBe([1, 2, 3, 4, 5])
        ->and(array_column(($this->cards)(), 'status'))->toBe(['withdrawn', 'pending'])
        ->and(($this->cards)()[1]['text'])->toBe('Nastavit pracovní dobu firmy? po–čt 07:00–16:00, pá 07:00–12:00.');
});
