<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeWorkingHours\ProposeWorkingHoursTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Proposals\Commands\SetCompanyWorkingHours\SetCompanyWorkingHoursCommand;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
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
 * | T1 návrh po–pá 7–16 čeká, T2 „v pátek jen do dvanácti“ | model pošle celý týden z paměti s opraveným pátkem; karta T2 nahradí T1 a nese celý týden |
 * | T1 návrh, T2 nejdřív `withdraw_proposal`, pak celý týden z paměti | karta T2 nese T1 s opravou, výsledek bez upozornění |
 * | T1 návrh, T2 nejdřív `withdraw_proposal`, pak jen pátek | karta vychází z dnešní doby (po–čt 8–16), výsledek nese upozornění `DROPPED` (pojistka kódu) |
 * | totéž, ale stažení je starší než okno paměti nástrojů | karta vychází z dnešní doby, výsledek bez upozornění (týden z paměti už Bára nevyčte) |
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

// T1 návrh po–pá 7–16; T2: Bára návrh stáhne a pošle `$days` (z paměti, nebo jen opravený pátek). Vrátí výsledek posledního volání.
$afterWithdrawal = function (Closure $days, bool $old = false): array {
    $week = fn (string $from) => [1 => [[$from, '16:00']], 2 => [[$from, '16:00']], 3 => [[$from, '16:00']], 4 => [[$from, '16:00']], 5 => [[$from, '16:00']]];
    ToolMemories::say($this->scene, 'Pracuju po–pá od sedmi do čtyř.', Reply::withToolCall(ProposeWorkingHoursTool::NAME, ($this->days)($week('07:00'))));
    TimeTravel::to($this, '2026-11-09 10:04');
    $card = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where(DB::raw("payload->'command'->>'type'"), SetCompanyWorkingHoursCommand::NAME)->value('id'));

    $model = ToolMemories::say($this->scene, 'V pátek jen do dvanácti.', Reply::withToolCall(WithdrawProposalTool::NAME, ['proposal_id' => $card]), function (Prompt $prompt) use ($days, $old): Reply {
        // Stažení je starší než okno paměti nástrojů (72 h): Bára týden z paměti už nevyčte.
        if ($old) {
            DB::connection(Connections::OWNER)->table('proposals')->where('company_id', $this->scene->company->id)->update(['withdrawn_at' => now()->subDays(5)]);
        }
        $input = ToolMemories::remembered($prompt, ProposeWorkingHoursTool::NAME)['input'];

        return Reply::withToolCall(ProposeWorkingHoursTool::NAME, $days($input));
    });

    return [ReplyTurns::results($model)[1][0], ($this->cards)()];
};

it('T2 nejdřív stáhne T1 a pošle celý týden z paměti: karta nese T1 s opravou, bez upozornění', function () use ($afterWithdrawal) {
    [$result, $cards] = $afterWithdrawal->call($this, fn (array $input) => [...$input, 'days' => array_map(fn (array $day) => $day['day'] === 5 ? ['day' => 5, 'ranges' => [['from' => '07:00', 'to' => '12:00']]] : $day, $input['days'])]);

    expect($result)->not->toContain(ProposeWorkingHoursTool::DROPPED)
        ->and(array_column($cards, 'status'))->toBe(['withdrawn', 'pending'])
        ->and($cards[1]['text'])->toBe('Nastavit pracovní dobu firmy? po–čt 07:00–16:00, pá 07:00–12:00.');
});

it('T2 stáhne T1 a pošle jen pátek: karta vychází z dnešní doby a výsledek to oznámí (pojistka kódu)', function () use ($afterWithdrawal) {
    [$result, $cards] = $afterWithdrawal->call($this, fn (array $input) => [...$input, 'days' => [['day' => 5, 'ranges' => [['from' => '07:00', 'to' => '12:00']]]]]);

    expect($result)->toContain(ProposeWorkingHoursTool::DROPPED)
        ->and($cards[1]['text'])->toBe('Nastavit pracovní dobu firmy? po–čt 08:00–16:00, pá 07:00–12:00.');
});

it('stažení starší než okno paměti: po jednom dni se upozornění nepřipojí', function () use ($afterWithdrawal) {
    [$result, $cards] = $afterWithdrawal->call($this, fn (array $input) => [...$input, 'days' => [['day' => 5, 'ranges' => [['from' => '07:00', 'to' => '12:00']]]]], true);

    expect($result)->not->toContain(ProposeWorkingHoursTool::DROPPED)
        ->and($cards[1]['text'])->toBe('Nastavit pracovní dobu firmy? po–čt 08:00–16:00, pá 07:00–12:00.');
});
