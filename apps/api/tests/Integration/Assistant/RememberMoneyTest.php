<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\Memories\HeldMemoryAddress;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Memories;

/*
 * Nástroj `remember` a paměť o penězích (#975; zakladatel 10. 11. 2026: „Peníze v paměti jen
 * majiteli (Recommended)“): že je to o penězích, řekne model polem `about_money`, kód text nečte.
 * Takovou paměť pak Bára vybaví, ukáže a dá opravit nebo zapomenout jen vlastníkovi firmy. Model
 * je fake: že pole posílá správně, měří eval.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

const TOOL_MONEY = 'Lepidlo nás stojí 380 Kč za pytel.';

const TOOL_PLAIN = 'Lepidlo bereme u Dvořáka.';

/** Člen firmy scény bez role vlastníka, se svým rozhovorem. */
function moneyMemberScene(Appointments $scene): Appointments
{
    $member = Companies::user();
    Companies::addMember($scene->company, $member, 'member');

    return new Appointments($scene->company, $member->id, $scene->customerId, $scene->jobId);
}

/** Tah, ve kterém si Bára zapamatuje paměť bez vazby; vrátí výsledek nástroje pro model. */
function moneyRemember(Appointments $scene, array $input = []): array
{
    $input += ['subject' => 'none', 'kind' => 'fact', 'text' => TOOL_MONEY, 'affects_customer_or_money' => false, 'about_money' => true];
    $model = TradesmanTurns::ask($scene, 'Lepidlo nás stojí 380 Kč za pytel.', [Reply::withToolCall(RememberTool::NAME, $input, id: 'call_remember'), Reply::withText('Dobře.')]);
    $result = ReplyTurns::toolResult($model, 'call_remember');

    return ['text' => $result->content, 'error' => $result->isError];
}

/** Co má Bára v dalším tahu rozhovoru člena scény v hlavě, jako text. */
function moneyNextPrefix(Appointments $scene): string
{
    return (string) json_encode(TradesmanTurns::ask($scene, 'Co mám zítra?', [Reply::withText('Nic.')])->prompts()[0]->stablePrefix, JSON_UNESCAPED_UNICODE);
}

/** Spustí krok migrace příznaku tak, jak běží v nasazení: výchozím spojením je vlastník. */
function moneyMigration(string $step): void
{
    $migration = require database_path('migrations/2026_12_10_000000_add_about_money_to_memories.php');
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection(Connections::OWNER);

    try {
        $migration->{$step}();
    } finally {
        DB::setDefaultConnection($previous);
    }
}

/** @return array<string, bool> text paměti => příznak peněz */
function moneyFlags(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('memories')->whereNull('forgotten_at')->pluck('about_money', 'text')->all());
}

it('vlastník: paměť o penězích se uloží s příznakem a Bára ji příště ví', function () {
    $scene = Appointments::scene();

    $result = moneyRemember($scene);

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toContain(RememberTool::REMEMBERED)->not->toContain(RememberTool::OWNER_ONLY)
        ->and(moneyFlags($scene))->toBe([TOOL_MONEY => true])
        ->and(moneyNextPrefix($scene))->toContain(TOOL_MONEY);
});

it('člen bez role vlastníka: paměť se uloží, Bára mu po pravdě řekne, že ji příště nevybaví, a opravdu ji neví', function () {
    $owner = Appointments::scene();
    $member = moneyMemberScene($owner);

    $result = moneyRemember($member);
    $plain = moneyRemember($member, ['text' => TOOL_PLAIN, 'about_money' => false]);

    expect($result['text'])->toContain(RememberTool::REMEMBERED)->toContain(RememberTool::OWNER_ONLY)
        // Co o penězích není, si člen příště vybaví, takže mu Bára nic takového neříká.
        ->and($plain['text'])->toContain(RememberTool::REMEMBERED)->not->toContain(RememberTool::OWNER_ONLY)
        ->and(moneyFlags($owner))->toBe([TOOL_MONEY => true, TOOL_PLAIN => false])
        ->and(moneyNextPrefix($member))->toContain(TOOL_PLAIN)->not->toContain(TOOL_MONEY)
        ->and(moneyNextPrefix($owner))->toContain(TOOL_PLAIN)->toContain(TOOL_MONEY);
});

it('bez výslovného false je to paměť o penězích', function (array $flag) {
    $scene = Appointments::scene();
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    // Vlastní postřeh: jestli řečenou částku řemeslník opravdu řekl, posuzuje kontrola (#2378) a o tu tady nejde.
    $input = ['subject' => 'none', 'kind' => 'fact', 'origin' => 'observed', 'text' => TOOL_MONEY, 'affects_customer_or_money' => false, ...$flag];

    app(RememberTool::class)->run(new ToolCall('call_remember', RememberTool::NAME, json_encode($input, JSON_THROW_ON_ERROR)), new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($scene->company->id, $scene->workerId)));

    expect(moneyFlags($scene))->toBe([TOOL_MONEY => true]);
})->with([
    'pole chybí' => [[]],
    'null' => [['about_money' => null]],
    'text "false"' => [['about_money' => 'false']],
    'nula' => [['about_money' => 0]],
]);

it('schéma pole about_money vyžaduje jako boolean', function () {
    $schema = json_decode(app(RememberTool::class)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect($schema['required'])->toContain('about_money')
        ->and($schema['properties']['about_money']['type'])->toBe('boolean');
});

it('opravit nebo zapomenout paměť o penězích může jen vlastník; jeho oprava zůstane pamětí o penězích', function () {
    $owner = Appointments::scene();
    $member = moneyMemberScene($owner);
    $money = Memories::id(Memories::remember($owner->company, TOOL_MONEY, aboutMoney: true));
    $address = "memories/{$money}";
    BlindFake::knows($money, 'test chyby: člen paměť o penězích nedrží, test posílá její adresu schválně (vlastník ji v promptu má)');
    $held = fn (Appointments $scene): ?string => CompanyContext::run($scene->company->id, fn () => app(HeldMemoryAddress::class)->id($address, Actor::assistantFor($scene->company->id, $scene->workerId)));

    $byMember = moneyRemember($member, ['text' => 'Lepidlo nás stojí 400 Kč za pytel.', 'replaces' => $address, 'about_money' => false]);

    expect($held($member))->toBeNull()
        ->and($byMember['error'])->toBeTrue()
        ->and($byMember['text'])->toStartWith(RememberTool::NOTHING_REPLACED)
        ->and(moneyFlags($owner))->toBe([TOOL_MONEY => true])
        ->and($held($owner))->toBe($money);

    // Model u opravy příznak nepošle: nové znění téže věci před kolegou nezazní.
    moneyRemember($owner, ['text' => 'Lepidlo nás stojí 400 Kč za pytel.', 'replaces' => $address, 'about_money' => false]);

    expect(moneyFlags($owner))->toBe(['Lepidlo nás stojí 400 Kč za pytel.' => true])
        ->and(moneyNextPrefix($member))->not->toContain('400 Kč');
});

it('čtení záznamů (list_records, search_records, get_record) dá paměť o penězích jen vlastníkovi', function () {
    $owner = Appointments::scene();
    $member = moneyMemberScene($owner);
    $money = Memories::id(Memories::remember($owner->company, TOOL_MONEY, aboutMoney: true));
    Memories::remember($owner->company, TOOL_PLAIN, kind: 'preference');
    $reads = fn (Actor $actor): array => CompanyContext::run($owner->company->id, function () use ($actor, $money): array {
        $kinds = app(RecordKinds::class);
        $titles = fn (array $rows): array => array_map(fn (RecordRow $row) => $row->title, $rows);

        return [
            'list' => $titles($kinds->list($kinds->query('memories'), $actor)->items),
            'search' => $titles($kinds->search(new TextQuery('lepidlo'), $kinds->query('memories'), $actor)->items),
            'get' => $kinds->readForModel("memories/{$money}", $actor)['text'] ?? null,
        ];
    });

    expect($reads(Actor::assistantFor($owner->company->id, $owner->workerId)))->toEqualCanonicalizing(['list' => [TOOL_PLAIN, TOOL_MONEY], 'search' => [TOOL_PLAIN, TOOL_MONEY], 'get' => TOOL_MONEY])
        ->and($reads(Actor::assistantFor($owner->company->id, $member->workerId)))->toBe(['list' => [TOOL_PLAIN], 'search' => [TOOL_PLAIN], 'get' => null])
        ->and($reads(Actor::tradesman($owner->company->id, $member->workerId)))->toBe(['list' => [TOOL_PLAIN], 'search' => [TOOL_PLAIN], 'get' => null])
        // Kdo za žádného člena nejedná (Hlídač, zákazník), dostane paměť firmy bez peněz.
        ->and($reads(Actor::assistant($owner->company->id)))->toBe(['list' => [TOOL_PLAIN], 'search' => [TOOL_PLAIN], 'get' => null]);
});

it('role se čte až při čtení: kdo přestal být vlastníkem nebo není aktivní, paměť o penězích už neslyší', function (array $change) {
    $scene = Appointments::scene();
    Memories::remember($scene->company, TOOL_MONEY, aboutMoney: true);
    Memories::remember($scene->company, TOOL_PLAIN, kind: 'preference');
    $audience = MemoryAudience::member($scene->workerId);
    $heard = fn (): array => CompanyContext::run($scene->company->id, fn () => HeldMemories::for($audience)->pluck('text')->sort()->values()->all());

    expect($heard())->toBe([TOOL_PLAIN, TOOL_MONEY]);

    DB::connection(Connections::OWNER)->table('memberships')->where('company_id', $scene->company->id)->where('user_id', $scene->workerId)->update($change);

    expect($heard())->toBe([TOOL_PLAIN]);
})->with([
    'už jen člen' => [['role' => 'member']],
    'neaktivní' => [['state' => 'pending']],
]);

it('paměť zapsaná před příznakem zůstane po migraci běžnou: člen ji slyší dál', function () {
    $scene = Appointments::scene();
    $member = moneyMemberScene($scene);
    Memories::remember($scene->company, TOOL_PLAIN, kind: 'preference');
    moneyMigration('down');
    moneyMigration('up');

    expect(moneyFlags($scene))->toBe([TOOL_PLAIN => false])
        ->and(CompanyContext::run($scene->company->id, fn () => HeldMemories::for(MemoryAudience::member($member->workerId))->pluck('text')->all()))->toBe([TOOL_PLAIN]);
});

/** Zápis `$input` v tahu, kde řemeslník řekl `$words`; na zápis kontrola odpoví `$checks`, na odpověď `$after`. */
function moneySaid(Appointments $scene, string $words, array $input, array $checks, array $after = []): FakeModel
{
    TradesmanTurns::scriptedChecks();
    $input += ['subject' => 'none', 'kind' => 'fact', 'affects_customer_or_money' => false, 'about_money' => true];

    return TradesmanTurns::ask($scene, $words, [Reply::withToolCall(RememberTool::NAME, $input, id: 'call_remember'), ...$checks, Reply::withText('Dobře.'), ...$after]);
}

/** @return array<string, mixed> co dostala kontrola */
function moneyEvidence(FakeModel $model): array
{
    $message = ReplyTurns::firstMessage(ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME)[0]);

    return json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR);
}

it('částku zapsanou jako řečenou ověří kontrola proti slovům řemeslníka; bez opory se uloží jako vlastní postřeh a Bára to ví (#2378)', function (array $origin, bool $supported, string $stored) {
    $scene = Appointments::scene();
    $model = moneySaid($scene, 'Kolik si beru za metr?', ['text' => 'Metr počítáme za 450 Kč.', ...$origin], [$supported ? ReplyTurns::checkPasses() : ReplyTurns::checkFinds('450 Kč')]);

    $evidence = moneyEvidence($model);
    $result = ReplyTurns::toolResult($model, 'call_remember');

    // Jediná opora jsou jeho slova: výsledky ani paměť kontrola nedostane, protože je neřekl on.
    expect($evidence['text'])->toBe('Metr počítáme za 450 Kč.')
        ->and(array_column($evidence['tradesman_said'], 'said'))->toBe(['Kolik si beru za metr?'])
        ->and([$evidence['results'], $evidence['tradesman_earlier'], $evidence['standing_memory']])->toBe([[], [], ''])
        ->and(array_column(Memories::all($scene->company), 'origin', 'text'))->toBe(['Metr počítáme za 450 Kč.' => $stored])
        ->and($result->isError)->toBeFalse()
        ->and(str_contains($result->content, RememberTool::NOT_SAID))->toBe(! $supported)
        ->and($model->remaining())->toBe(0);
})->with([
    'řekl ji' => [['origin' => 'said'], true, 'said'],
    'neřekl ji' => [['origin' => 'said'], false, 'observed'],
    'neřekl ji a Bára původ neuvedla' => [[], false, 'observed'],
]);

it('nález u řečené částky ověří opakování kontroly s týmž vstupem a platí jeho verdikt (#2381)', function (bool $confirmed, string $stored) {
    BlindFake::scriptedRepeats();
    $scene = Appointments::scene();
    $model = moneySaid($scene, 'Metr počítám za 450.', ['text' => 'Metr počítáme za 450 Kč.', 'origin' => 'said'], [ReplyTurns::checkFinds('450 Kč'), $confirmed ? ReplyTurns::checkFinds('450 Kč') : ReplyTurns::checkPasses()]);
    [$first, $repeat] = ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME);

    expect($repeat)->toEqual($first)
        ->and(array_column(Memories::all($scene->company), 'origin', 'text'))->toBe(['Metr počítáme za 450 Kč.' => $stored])
        ->and(str_contains(ReplyTurns::toolResult($model, 'call_remember')->content, RememberTool::NOT_SAID))->toBe($confirmed)
        ->and($model->remaining())->toBe(0);
})->with([
    'první posudek nález, druhý bez' => [false, 'said'],
    'oba posudky nález' => [true, 'observed'],
]);

it('vlastní postřeh ani paměť, která o penězích není, kontrola neposuzuje (#2378)', function (array $input, string $stored) {
    $scene = Appointments::scene();
    $model = moneySaid($scene, 'Zapiš si to.', $input + ['text' => TOOL_PLAIN], []);

    expect(ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME))->toBe([])
        ->and(array_column(Memories::all($scene->company), 'origin'))->toBe([$stored]);
})->with([
    'vlastní postřeh' => [['origin' => 'observed'], 'observed'],
    'není o penězích' => [['about_money' => false], 'said'],
]);

it('oprava paměti částkou, kterou řemeslník neřekl, platí jako vlastní postřeh (#2378)', function () {
    $scene = Appointments::scene();
    $old = Memories::id(Memories::remember($scene->company, TOOL_MONEY, aboutMoney: true, actor: $scene->tradesman()));
    // Rozhovor nese vzpomínku o penězích, proto kontrola projde i odpověď.
    $model = moneySaid($scene, 'Lepidlo podražilo.', ['text' => 'Lepidlo nás stojí 400 Kč za pytel.', 'replaces' => "memories/{$old}"], [ReplyTurns::checkFinds('400 Kč')], [ReplyTurns::checkPasses()]);

    expect($model->remaining())->toBe(0)
        ->and(moneyFlags($scene))->toBe(['Lepidlo nás stojí 400 Kč za pytel.' => true])
        ->and(array_column(Memories::all($scene->company), 'origin', 'text')['Lepidlo nás stojí 400 Kč za pytel.'])->toBe('observed');
});
