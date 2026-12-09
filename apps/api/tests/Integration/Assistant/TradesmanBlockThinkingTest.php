<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Actions\Actor;
use App\Domain\Actions\HardLimit;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\Internal\TurnRounds;
use App\Domain\Assistant\Modes\Tradesman\Thinking\TurnThinking;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\FreeTime\FreeTimeTool;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Conversation\Actions\AttachEntryThinking;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Přemýšlení u posledního bloku tahu (#760): když Bára tah zakončí jen blokem bez závěrečné věty,
 * její přemýšlení zůstane u bloku, aby řádek „Přemýšlela X s“ fungoval i po návratu do rozhovoru.
 * Tah zapisuje kroky a záznamy volání vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Turns::startAt(Appointments::at('2026-11-09 10:00'));
});

function freeTimeOn(string $day, string $text = ''): Reply
{
    return Reply::withToolCall(FreeTimeTool::NAME, ['from' => $day, 'to' => $day], text: $text);
}

/** @return list<array<string, mixed>> */
function blocksOf(Appointments $scene): array
{
    return array_values(array_filter(TradesmanTurns::api($scene), fn (array $entry) => $entry['kind'] === 'block'));
}

/** Volání nástroje, které skončí chybou (rozsah pozpátku): blok nevznikne. */
function failedFreeTime(string $text = ''): Reply
{
    return Reply::withToolCall(FreeTimeTool::NAME, ['from' => '2026-11-12', 'to' => '2026-11-10'], text: $text);
}

/** Volné časy `$count` různých dní od pondělí 9. 11. 2026, bez přemýšlení. */
function freeTimeDays(int $from, int $count): array
{
    return array_map(fn (int $i) => freeTimeOn(CarbonImmutable::parse('2026-11-09')->addDays($i)->toDateString()), range($from, $from + $count - 1));
}

/** Kola až po pojistku kol jádra (#1274), přemýšlení v prvním a posledním. */
function repliesUpToRoundGuard(): array
{
    return [
        freeTimeOn('2026-11-09', 'Začnu dneškem.'),
        ...freeTimeDays(1, TurnRounds::LIMIT - 2),
        freeTimeOn(CarbonImmutable::parse('2026-11-09')->addDays(TurnRounds::LIMIT - 1)->toDateString(), 'A poslední den.'),
    ];
}

/** Pevná hranice odmítne každý zápis přemýšlení: rozhovor řekne ne, tah jde dál. */
function refuseThinkingWrites(): void
{
    $limit = new class implements HardLimit
    {
        public function check(Actor $actor, Action $action): ?string
        {
            return $action instanceof AttachEntryThinking ? 'Teď ne.' : null;
        }
    };
    app()->bind('test.thinking_limit', fn () => $limit);
    app()->tag('test.thinking_limit', ActionsServiceProvider::HARD_LIMITS);
}

function expectThinkingWarning(): void
{
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => $message === 'Přemýšlení se k záznamu tahu nezapsalo.')->once();
}

it('tah končící jedním blokem: čtení rozhovoru vrátí přemýšlení u bloku s textem a délkou', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [freeTimeOn('2026-11-10', 'Mrknu do kalendáře.'), Reply::withText('')]);

    [$block] = blocksOf($scene);

    expect($block['thinking']['text'])->toBe('Mrknu do kalendáře.')
        ->and($block['thinking']['duration_ms'])->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($block['block']['type'])->toBe('free_time');
});

it('dva bloky: přemýšlení je jen u posledního', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám volno?', [
        freeTimeOn('2026-11-10', 'Nejdřív úterý.'),
        freeTimeOn('2026-11-11', 'Ještě středa.'),
        Reply::withText(''),
    ]);

    [$first, $last] = blocksOf($scene);

    expect($first['thinking'])->toBeNull()
        ->and($last['thinking']['text'])->toBe("Nejdřív úterý.\n\nJeště středa.");
});

it('tah se závěrečným textem: přemýšlení je u textu, blok ho nemá', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [freeTimeOn('2026-11-10', 'Mrknu do kalendáře.'), Reply::withText('Zítra máš volno.')]);

    $entries = TradesmanTurns::api($scene);

    expect($entries[1]['kind'])->toBe('block')
        ->and($entries[1]['thinking'])->toBeNull()
        ->and($entries[2]['kind'])->toBe('text_assistant')
        ->and($entries[2]['thinking']['text'])->toBe('Mrknu do kalendáře.');
});

it('tah bez bloku i bez závěrečného textu ani po výtkách nespadne a přemýšlení nikam nedá; řemeslník dostane jen předání (#1712)', function () {
    $scene = Appointments::scene();
    // Předchozí tah má blok: cizí přemýšlení k němu nesmí.
    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [freeTimeOn('2026-11-10'), Reply::withText('Zítra máš volno.')]);
    $before = blocksOf($scene);

    TradesmanTurns::ask($scene, 'Kdy mám volno?', [failedFreeTime('Mrknu do kalendáře.'), ...array_fill(0, TurnLoop::MAX_RETURNED_ANSWERS + 1, Reply::withText(''))]);

    expect(array_column(TradesmanTurns::entries($scene), 0))->toBe(['text_user', 'block', 'text_assistant', 'text_user'])
        ->and(blocksOf($scene))->toBe($before)
        ->and($before[0]['thinking'])->toBeNull()
        ->and(array_column(Turns::all($scene->company), 'state'))->toBe(['done', 'done'])
        ->and(array_column(array_column(Turns::handoffs($scene->company), 'payload'), 'reason'))->toBe(['unfinished_reply']);
});

it('tah, který došel na pojistku kol a má blok, nechá přemýšlení u posledního bloku včetně textu poslední odpovědi', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám volno?', repliesUpToRoundGuard());

    $blocks = blocksOf($scene);

    expect($blocks)->toHaveCount(TurnRounds::LIMIT)
        ->and(array_column(array_slice($blocks, 0, -1), 'thinking'))->each->toBeNull()
        ->and(end($blocks)['thinking']['text'])->toBe("Začnu dneškem.\n\nA poslední den.")
        ->and(Turns::handoffs($scene->company)[0]['payload']['reason'])->toBe('tool_limit');
});

it('obnovený tah: pád až po zápisu přemýšlení, nový běh dá stejný výsledek a žádný dvojí zápis', function () {
    $scene = Appointments::scene();
    Turns::breakTurnEnd();

    expect(fn () => TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [freeTimeOn('2026-11-10', 'Mrknu do kalendáře.'), Reply::withText('')]))->toThrow(TurnFailed::class);
    [$first] = blocksOf($scene);

    Turns::repairInserts();
    FakeModel::swap([]);
    TradesmanTurns::run($scene);

    [$block] = blocksOf($scene);

    expect($first['thinking']['text'])->toBe('Mrknu do kalendáře.')
        ->and($block['thinking'])->toBe($first['thinking'])
        ->and(CompanyContext::run($scene->company->id, fn () => DB::table('action_invocations')->where('command_type', AttachEntryThinking::class)->count()))->toBe(1)
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('blok bez přemýšlení zůstává platný: tah, který před nástrojem nic nenapsal, ho nemá', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [freeTimeOn('2026-11-10'), Reply::withText('')]);

    expect(blocksOf($scene)[0]['thinking'])->toBeNull()
        ->and(CompanyContext::run($scene->company->id, fn () => DB::table('action_invocations')->where('command_type', AttachEntryThinking::class)->count()))->toBe(0);
});

it('délka na pojistce kol běží do konce posledního volání, ne „Přemýšlela 0 s“', function () {
    $scene = Appointments::scene();
    $replies = repliesUpToRoundGuard();
    $last = array_pop($replies);
    TradesmanTurns::ask($scene, 'Kdy mám volno?', [...$replies, function () use ($last): Reply {
        usleep(30_000);

        return $last;
    }]);
    $turn = Turns::first($scene->company);
    $steps = CompanyContext::run($scene->company->id, fn () => DB::table('assistant_turn_steps')->where('turn_id', $turn->id)->where('kind', 'model_reply')->orderBy('seq')->get());

    expect(app(TurnThinking::class)->of($turn)?->durationMs)
        ->toBe((int) round($turn->startedAt->diffInMilliseconds(CarbonImmutable::parse($steps->last()->created_at))))
        ->toBeGreaterThanOrEqual(30);
});

/** Volání, které založí kartu a zapíše odkaz na ni do rozhovoru (otázka v rozhovoru kartu nezakládá, #1816). */
function blockThinkingCard(): Reply
{
    return Reply::withToolCall(ProposeRuleTool::NAME, ['kind' => 'free', 'sentence' => 'Ráno nevolej.', 'scope' => 'company', 'about_price_or_discount' => false]);
}

it('odkaz na návrh zapsaný za blokem přemýšlení od bloku neodvede', function () {
    Queue::fake();
    $scene = Appointments::scene();
    Turns::drainEvents();

    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [
        freeTimeOn('2026-11-10', 'Mrknu do kalendáře.'),
        blockThinkingCard(),
        function (): Reply {
            Turns::drainEvents();

            return Reply::withText('');
        },
    ]);

    expect(array_column(TradesmanTurns::entries($scene), 0))->toBe(['text_user', 'block', 'proposal_ref'])
        ->and(blocksOf($scene)[0]['thinking']['text'])->toBe('Mrknu do kalendáře.');
});

it('na pojistce kol s odkazem na návrh za posledním blokem zůstane přemýšlení u bloku', function () {
    Queue::fake();
    $scene = Appointments::scene();
    Turns::drainEvents();

    TradesmanTurns::ask($scene, 'Kdy mám volno?', [
        freeTimeOn('2026-11-09', 'Začnu dneškem.'),
        blockThinkingCard(),
        ...freeTimeDays(1, TurnRounds::LIMIT - 3),
        function (): Reply {
            Turns::drainEvents();

            return failedFreeTime('Ještě jednou.');
        },
    ]);

    $kinds = array_column(TradesmanTurns::entries($scene), 0);
    $blocks = blocksOf($scene);

    expect(end($kinds))->toBe('proposal_ref')
        ->and($blocks)->toHaveCount(TurnRounds::LIMIT - 2)
        ->and(end($blocks)['thinking']['text'])->toBe("Začnu dneškem.\n\nJeště jednou.");
});

it('tah se závěrečným textem, který ještě projde zálohou, přemýšlení na blok nedá', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [freeTimeOn('2026-11-10', 'Mrknu do kalendáře.'), Reply::withText('Zítra máš volno.')]);

    app(TurnModes::class)->of(AssistantMode::Tradesman)->afterFallback(Turns::first($scene->company));

    expect(blocksOf($scene)[0]['thinking'])->toBeNull();
});

it('odmítnutý zápis přemýšlení se jen zaloguje, tah ani záloha nespadnou', function (array $replies, int $handoffs) {
    refuseThinkingWrites();
    Log::spy();
    $scene = Appointments::scene();

    TradesmanTurns::ask($scene, 'Kdy mám volno?', $replies);

    expectThinkingWarning();
    expect(array_column(blocksOf($scene), 'thinking'))->each->toBeNull()
        ->and(Turns::all($scene->company)[0]->state)->toBe('done')
        ->and(Turns::handoffs($scene->company))->toHaveCount($handoffs);
})->with([
    'konec tahu' => [fn () => [freeTimeOn('2026-11-10', 'Mrknu do kalendáře.'), Reply::withText('')], 0],
    'záloha na pojistce kol' => [fn () => repliesUpToRoundGuard(), 1],
]);

it('jiné přemýšlení u téhož bloku se jen zaloguje a první zůstane', function () {
    Log::spy();
    $scene = Appointments::scene();

    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [freeTimeOn('2026-11-10', 'Mrknu do kalendáře.'), function () use ($scene): Reply {
        UserContext::run($scene->workerId, function () use ($scene): void {
            $block = CompanyContext::run($scene->company->id, fn () => ConversationEntry::query()->where('kind', 'block')->firstOrFail());
            app(Conversation::class)->attachThinking(Actor::assistantFor($scene->company->id, $scene->workerId), new AttachEntryThinking($block->id, new EntryThinking('První.', 1)));
        });

        return Reply::withText('');
    }]);

    expectThinkingWarning();
    expect(blocksOf($scene)[0]['thinking'])->toBe(['text' => 'První.', 'duration_ms' => 1])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});
