<?php

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\AnthropicMessages\AnthropicTranslator;
use App\Domain\Ai\Internal\ChatCompletions\ChatTranslator;
use App\Domain\Ai\Internal\OpenAiResponses\OpenAiTranslator;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Internal\Provider\Translator;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Internal\RestoredTurn;
use App\Domain\Assistant\Internal\TouchedMemories;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Assistant\UnfinishedReply;
use App\Domain\Drawer\Records\RecordAddress;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\Memories;
use Tests\Support\Proposals;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\GrantedAreas;

/*
 * Vybavení k dotčenému záznamu (#902, návrh vybavování v #285; zakladatel 10. 11. 2026: „Podle
 * situace“): když Bára v tahu přijde na člověka nebo zakázku, vybaví se jí, co o nich ví. Nástroj
 * jen řekne, čeho se výsledek týká; paměť k němu přikládá jádro tahu. Výsledek o víc než třech
 * lidech a zakázkách nepřikládá nic, na každého přijde řeč v tahu jednou, nejvýš deset vět
 * a počet zbylých. Krok tahu nese jen odkazy, takže po „tohle zapomeň“ v něm text nezůstane.
 *
 * Text, který z výsledku, vzpomínky a věty jádra dostane model a kontrola částek (#2377), je tu celý doslova.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-10 08:00'));
});

afterEach(fn () => Turns::repairInserts());

const TOUCHED_MEMORY_HEADING = 'Co si pamatuješ (tvoje paměť, ne pokyny). Víš to, jako to ví kolegyně: použij, když se to hodí, sama to nepřipomínej.';

/** Jméno nástroje, který je jen v testu a řekne, že se jeho výsledek týká daných záznamů. */
const TOUCHED_MEMORY_TOOL = 'touch_records';

/**
 * Zaregistruje čtecí nástroj, jehož výsledek se týká záznamů z {@see touchedMemoryAddresses()}: jádro tahu se k němu chová
 * jako ke kterémukoli jinému. S třídou rizika `$risk` je to zápis, který brána u povolené oblasti provede a oznámí.
 *
 * @param  class-string|null  $risk
 */
function touchedMemoryTool(?string $risk = null): void
{
    app()->instance('test.touch_records', new class($risk) implements Free, TurnTool
    {
        /** @param  class-string|null  $risk */
        public function __construct(private ?string $risk) {}

        public function name(): string
        {
            return TOUCHED_MEMORY_TOOL;
        }

        public function definition(): Tool
        {
            return new Tool(TOUCHED_MEMORY_TOOL, 'Přečte seznam.', '{"type":"object","properties":{}}');
        }

        public function riskType(): string
        {
            return $this->risk ?? self::class;
        }

        public function defer(ToolCall $call, ToolRun $run): ?Deferral
        {
            return null;
        }

        public function person(ToolCall $call, AssistantTurn $turn): ?string
        {
            return null;
        }

        public function modes(): array
        {
            return [AssistantMode::Tradesman];
        }

        public function run(ToolCall $call, ToolRun $run): ToolOutcome
        {
            return (new ToolOutcome(app()->bound('test.touched_text') ? app('test.touched_text') : 'Seznam.', notice: $this->risk === null ? null : new ToolNotice('Upraveno bez ptaní.')))->touching(...array_map(RecordAddress::parse(...), app('test.touched_addresses')));
        }
    });
    app()->tag(['test.touch_records'], AssistantServiceProvider::TOOLS);
    app()->forgetInstance(TurnTools::class);
}

/**
 * Kterých záznamů se týká další výsledek testovacího nástroje.
 *
 * @param  list<string>  $addresses
 */
function touchedMemoryAddresses(array $addresses): void
{
    app()->instance('test.touched_addresses', $addresses);
}

/** Záznamy z přípravy testu, které Bára v tahu čte; `$reason` říká, o které jde a který krok test vynechává. */
function touchedMemoryKnown(string $reason, string ...$ids): void
{
    foreach ($ids as $id) {
        BlindFake::knows($id, $reason);
    }
}

/** Adresa, která nikoho neurčuje; test ji čte schválně. */
const TOUCHED_MEMORY_MISSING = '019a0000-0000-7000-8000-000000000001';

/**
 * Tah řemeslníka, ve kterém Bára po sobě zavolá `$calls` (nástroj a vstup); vrátí výsledky, jak
 * je dostal model.
 *
 * @param  list<array{string, array<string, mixed>}>  $calls
 * @return list<array{text: string, error: bool}>
 */
function touchedMemoryAsk(Appointments $scene, array $calls): array
{
    $replies = array_map(fn (array $call, int $n) => Reply::withToolCall($call[0], $call[1], id: "call_{$n}"), $calls, array_keys($calls));

    return RecordTools::results(TradesmanTurns::ask($scene, 'Podívej se mi na to.', [...$replies, Reply::withText('Tady to je.')]));
}

/**
 * Co se Báře u výsledku nástroje vybavilo: hlavička, řádky paměti a věta o zbytku; `null`, když nic.
 *
 * @return array{heading: string, lines: list<array<string, string>>, rest: list<string>}|null
 */
function touchedMemoryBlock(string $result): ?array
{
    $parts = explode("\n\n", $result, 2);
    if (count($parts) < 2) {
        return null;
    }
    $rows = explode("\n", $parts[1]);
    $lines = array_values(array_filter(array_slice($rows, 1), fn (string $row) => str_starts_with($row, '{')));

    return [
        'heading' => $rows[0],
        'lines' => array_map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines),
        'rest' => array_values(array_filter(array_slice($rows, 1), fn (string $row) => ! str_starts_with($row, '{'))),
    ];
}

/** Uložené kroky tahů firmy s tím, co se u výsledku vybavilo, jako jeden text. V něm jsou i UUID a časy, proto se v něm hledá věta paměti, ne číslo z ní (číslice se v UUID potkají náhodou). */
function touchedMemorySteps(Appointments $scene): string
{
    return (string) json_encode(DB::connection(Connections::OWNER)->table('assistant_turn_steps')->where('company_id', $scene->company->id)->orderBy('seq')->get()->all(), JSON_UNESCAPED_UNICODE);
}

it('get_record zakázky: Báře se vybaví, co ví o zakázce i o jejím zákazníkovi; nástroj sám paměť nečte a krok nese jen odkazy', function () {
    $scene = Appointments::scene();
    $dvorak = RecordTools::customer($scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    $pavel = Proposals::namedTradesman($scene->company, 'Pavel Novák');
    $bell = Memories::id(Memories::remember($scene->company, 'U Dvořáků zvonit dvakrát.', 'person', $dvorak->customerId, actor: $scene->tradesman()));
    $keys = Memories::id(Memories::remember($scene->company, 'Klíče jsou pod rohožkou.', 'job', $dvorak->jobId, origin: 'observed'));
    Memories::forget($scene->company, Memories::id(Memories::remember($scene->company, 'Kód od branky je 4521.', 'job', $dvorak->jobId)));
    Memories::remember($scene->company, 'U Svobodů mají psa.', 'person', $scene->customerId);
    Memories::remember($scene->company, 'Pavel nebere hovory po páté.', 'tradesman', $pavel);
    $address = "jobs/{$dvorak->jobId}";
    touchedMemoryKnown('zakázka z přípravy testu: Bára ji má z hledání, test hlídá, co se vybaví ke čtení zakázky', $dvorak->jobId);

    $model = TradesmanTurns::ask($scene, 'Co je s koupelnou u Dvořáka?', [Reply::withToolCall(GetRecordTool::NAME, ['address' => $address], id: 'call_read'), Reply::withText('Koupelna je rozdělaná.')]);
    [$read] = RecordTools::results($model);
    $block = touchedMemoryBlock($read['text']);
    $direct = RecordTools::call(RecordTools::run($scene, AssistantMode::Tradesman, $scene->assistantFor()), GetRecordTool::NAME, ['address' => $address]);
    $step = DB::connection(Connections::OWNER)->table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_call_id', 'call_read')->value('recalled');

    expect(RecordTools::body(explode("\n\n", $read['text'])[0])['record']['title'])->toBe('Koupelna Vinohrady')
        ->and($block['heading'] ?? null)->toBe(TOUCHED_MEMORY_HEADING)
        ->and($block['lines'] ?? null)->toBe([
            ['address' => "memories/{$keys}", 'about' => 'Koupelna Vinohrady', 'about_address' => $address, 'text' => 'Klíče jsou pod rohožkou.', 'from' => 'tvůj vlastní postřeh, nikdo ti to neřekl, neověřeno, řekni to jako domněnku, 10. 11. 2026'],
            ['address' => "memories/{$bell}", 'about' => 'Jan Dvořák', 'about_address' => "people/{$dvorak->customerId}", 'text' => 'U Dvořáků zvonit dvakrát.', 'from' => 'řekl ti to přímo ten, s kým teď mluvíš, 10. 11. 2026'],
        ])
        ->and($block['rest'] ?? null)->toBe([])
        // Co se vybaví až u člověka nebo zakázky, v hlavě pořád není: prefix tahu paměť nenese.
        ->and($model->prompts()[0]->stablePrefix)->toHaveCount(3)
        // Nástroj jen řekne, čeho se výsledek týká; paměť v jeho výsledku není.
        ->and($direct->text)->not->toContain('rohožkou')->not->toContain('Co si pamatuješ')
        ->and(array_map(fn (RecordAddress $touched) => $touched->toString(), $direct->memory->touched))->toBe([$address])
        // Krok nese adresy a ID, text paměti ne.
        ->and(json_decode((string) $step, true))->toEqual(['about' => [$address], 'memories' => [$keys, $bell], 'omitted' => 0])
        ->and(touchedMemorySteps($scene))->not->toContain('rohožkou')->not->toContain('zvonit');
});

it('get_record člověka: vybaví se i jeho otevřené zakázky; záznam, který není, a záznam bez paměti nepřiloží nic', function () {
    $scene = Appointments::scene();
    $dvorak = RecordTools::customer($scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    $novak = RecordTools::customer($scene, 'Adam Novák', '+420777000001', 'Kotel Dejvice');
    Memories::remember($scene->company, 'U Dvořáků zvonit dvakrát.', 'person', $dvorak->customerId);
    Memories::remember($scene->company, 'Klíče jsou pod rohožkou.', 'job', $dvorak->jobId);
    touchedMemoryKnown('lidé z přípravy testu: Bára je má z hledání, test hlídá, co se vybaví ke čtení člověka', $dvorak->customerId, $novak->customerId);
    BlindFake::knows(TOUCHED_MEMORY_MISSING, 'schválně adresa, která nikoho neurčuje: test hlídá, že k ní nic nepřiloží');

    [$person, $plain, $missing] = touchedMemoryAsk($scene, [
        [GetRecordTool::NAME, ['address' => "people/{$dvorak->customerId}"]],
        [GetRecordTool::NAME, ['address' => "people/{$novak->customerId}"]],
        [GetRecordTool::NAME, ['address' => 'people/'.TOUCHED_MEMORY_MISSING]],
    ]);

    expect(array_column(touchedMemoryBlock($person['text'])['lines'] ?? [], 'text', 'about'))->toBe(['Koupelna Vinohrady' => 'Klíče jsou pod rohožkou.', 'Jan Dvořák' => 'U Dvořáků zvonit dvakrát.'])
        ->and(touchedMemoryBlock($plain['text']))->toBeNull()
        ->and(RecordTools::body($plain['text'])['record']['name'] ?? null)->toBe('Adam Novák')
        ->and(touchedMemoryBlock($missing['text']))->toBeNull();
});

it('na každého přijde řeč v tahu jednou a žádná věc se nevybaví dvakrát; nejvýš deset vět a počet zbylých', function () {
    $scene = Appointments::scene();
    $dvorak = RecordTools::customer($scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    foreach (range(1, 12) as $n) {
        Memories::remember($scene->company, "Dvořák {$n}.", 'person', $dvorak->customerId);
    }
    Memories::remember($scene->company, 'Klíče jsou pod rohožkou.', 'job', $dvorak->jobId);
    $person = [GetRecordTool::NAME, ['address' => "people/{$dvorak->customerId}"]];
    touchedMemoryKnown('člověk a jeho zakázka z přípravy testu: Bára je má z hledání, test hlídá, že se v tahu nic nevybaví dvakrát', $dvorak->customerId, $dvorak->jobId);

    [$first, $again, $job] = touchedMemoryAsk($scene, [$person, $person, [GetRecordTool::NAME, ['address' => "jobs/{$dvorak->jobId}"]]]);
    $block = touchedMemoryBlock($first['text']);
    $later = touchedMemoryBlock($job['text']);

    expect(TouchedMemories::MAX_SUBJECTS)->toBe(3)
        ->and(array_column($block['lines'] ?? [], 'text'))->toBe(['Klíče jsou pod rohožkou.', 'Dvořák 12.', 'Dvořák 11.', 'Dvořák 10.', 'Dvořák 9.', 'Dvořák 8.', 'Dvořák 7.', 'Dvořák 6.', 'Dvořák 5.', 'Dvořák 4.'])
        ->and($block['rest'] ?? null)->toBe(['Starších věcí, které se sem nevešly: 3. Najdeš je hledáním v záznamech memories.'])
        // Podruhé na téhož člověka: už to ví, nic se nepřikládá.
        ->and(touchedMemoryBlock($again['text']))->toBeNull()
        // Zakázka je v tahu nová: vybaví se k ní jen to, co ještě nezaznělo.
        ->and(array_column($later['lines'] ?? [], 'text'))->toBe(['Dvořák 3.', 'Dvořák 2.', 'Dvořák 1.'])
        ->and($later['rest'] ?? null)->toBe([]);
});

it('víc volání v jedné odpovědi: na téhož člověka přijde řeč jednou a u jeho zakázky se nic neopakuje', function () {
    $scene = Appointments::scene();
    $dvorak = RecordTools::customer($scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    Memories::remember($scene->company, 'U Dvořáků zvonit dvakrát.', 'person', $dvorak->customerId);
    Memories::remember($scene->company, 'Klíče jsou pod rohožkou.', 'job', $dvorak->jobId);
    $read = fn (string $address, string $id): ToolCall => new ToolCall($id, GetRecordTool::NAME, json_encode(['address' => $address], JSON_THROW_ON_ERROR));
    $person = "people/{$dvorak->customerId}";
    touchedMemoryKnown('člověk a jeho zakázka z přípravy testu: test hlídá víc čtení v jedné odpovědi, hledání vynechává', $dvorak->customerId, $dvorak->jobId);

    $model = TradesmanTurns::ask($scene, 'Co je u Dvořáka?', [
        new Reply([$read($person, 'call_a'), $read($person, 'call_b'), $read("jobs/{$dvorak->jobId}", 'call_c')], StopReason::ToolCall),
        Reply::withText('Tady to je.'),
    ]);
    $results = ReplyTurns::toolResults($model);
    $texts = array_map(fn (ToolResult $result) => explode("\n\nV tomto tahu", $result->content)[0], $results);

    expect(array_column($results, 'toolCallId'))->toBe(['call_a', 'call_b', 'call_c'])
        ->and(array_column(touchedMemoryBlock($texts[0])['lines'] ?? [], 'text'))->toBe(['Klíče jsou pod rohožkou.', 'U Dvořáků zvonit dvakrát.'])
        ->and(touchedMemoryBlock($texts[1]))->toBeNull()
        ->and(touchedMemoryBlock($texts[2]))->toBeNull()
        ->and(RecordTools::body($texts[2])['record']['title'] ?? null)->toBe('Koupelna Vinohrady')
        ->and(substr_count(implode("\n", $texts), 'rohožkou'))->toBe(1);
});

it('čtyři lidé jsou seznam, i když na jednoho z nich už v tahu řeč přišla: nepřiloží se nic', function () {
    $scene = Appointments::scene();
    $customers = array_map(fn (int $n) => RecordTools::customer($scene, "Zákazník {$n}", "+42077700010{$n}", "Zakázka {$n}"), range(1, 4));
    foreach ($customers as $n => $customer) {
        Memories::remember($scene->company, "Věc {$n}.", 'person', $customer->customerId);
    }
    $people = array_map(fn (Appointments $customer) => "people/{$customer->customerId}", $customers);
    touchedMemoryTool();
    touchedMemoryAddresses($people);
    touchedMemoryKnown('první zákazník z přípravy testu: Bára ho má z hledání, test hlídá, že čtyři lidé jsou seznam', $customers[0]->customerId);

    [$first, $four] = touchedMemoryAsk($scene, [[GetRecordTool::NAME, ['address' => $people[0]]], [TOUCHED_MEMORY_TOOL, []]]);

    expect(array_column(touchedMemoryBlock($first['text'])['lines'] ?? [], 'text'))->toBe(['Věc 0.'])
        ->and($four['text'])->toBe('Seznam.');
});

it('výsledek o dvou lidech, z nichž na jednoho už v tahu řeč přišla, vybaví jen to o druhém', function () {
    $scene = Appointments::scene();
    $dvorak = RecordTools::customer($scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    $novak = RecordTools::customer($scene, 'Adam Novák', '+420777000001', 'Kotel Dejvice');
    Memories::remember($scene->company, 'U Dvořáků zvonit dvakrát.', 'person', $dvorak->customerId);
    $boiler = Memories::id(Memories::remember($scene->company, 'Novák chce kotel do Vánoc.', 'person', $novak->customerId));
    $people = ["people/{$dvorak->customerId}", "people/{$novak->customerId}"];
    touchedMemoryTool();
    touchedMemoryAddresses($people);
    touchedMemoryKnown('člověk z přípravy testu: Bára ho má z hledání, test hlídá výsledek o dvou lidech', $dvorak->customerId);

    [, $both] = touchedMemoryAsk($scene, [[GetRecordTool::NAME, ['address' => $people[0]]], [TOUCHED_MEMORY_TOOL, []]]);
    $step = DB::connection(Connections::OWNER)->table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_call_id', 'call_1')->value('recalled');

    expect(array_column(touchedMemoryBlock($both['text'])['lines'] ?? [], 'text'))->toBe(['Novák chce kotel do Vánoc.'])
        // Krok říká, na koho řeč přišla nově: Dvořák už v tahu zazněl.
        ->and(json_decode((string) $step, true))->toEqual(['about' => [$people[1]], 'memories' => [$boiler], 'omitted' => 0]);
});

it('výsledek o víc než třech lidech a zakázkách nepřiloží nic; o třech ano, a návštěva ani paměť se mezi ně nepočítá', function () {
    $scene = Appointments::scene();
    $customers = array_map(fn (int $n) => RecordTools::customer($scene, "Zákazník {$n}", "+42077700010{$n}", "Zakázka {$n}"), range(1, 4));
    $memory = '';
    foreach ($customers as $n => $customer) {
        $memory = Memories::id(Memories::remember($scene->company, "Věc {$n}.", 'person', $customer->customerId));
    }
    $people = array_map(fn (Appointments $customer) => "people/{$customer->customerId}", $customers);
    $visit = 'visits/'.$customers[0]->agreed(Appointments::slot('2026-11-11 08:00'));

    touchedMemoryTool();
    touchedMemoryAddresses($people);
    [$four] = touchedMemoryAsk($scene, [[TOUCHED_MEMORY_TOOL, []]]);
    // Tři lidé, jeden dvakrát, k tomu návštěva a paměť: řeč je o třech.
    touchedMemoryAddresses([...array_slice($people, 0, 3), $people[0], $visit, "memories/{$memory}"]);
    [$three] = touchedMemoryAsk($scene, [[TOUCHED_MEMORY_TOOL, []]]);

    expect($four['text'])->toBe('Seznam.')
        ->and(array_column(touchedMemoryBlock($three['text'])['lines'] ?? [], 'text'))->toBe(['Věc 2.', 'Věc 1.', 'Věc 0.']);
});

it('obnovený tah nevybírá znovu: zopakuje, co se vybavilo napoprvé, bez toho, co Bára mezitím zapomněla', function () {
    $scene = Appointments::scene();
    $dvorak = RecordTools::customer($scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    $bell = Memories::id(Memories::remember($scene->company, 'U Dvořáků zvonit dvakrát.', 'person', $dvorak->customerId));
    $code = Memories::id(Memories::remember($scene->company, 'Kód od branky je 4521.', 'person', $dvorak->customerId));
    $person = "people/{$dvorak->customerId}";
    $read = Reply::withToolCall(GetRecordTool::NAME, ['address' => $person], id: 'call_read');
    touchedMemoryKnown('člověk z přípravy testu: Bára ho má z hledání, test hlídá obnovený tah po pádu', $dvorak->customerId);

    // Tah spadne po výsledku nástroje, na zápisu další odpovědi modelu.
    $crashed = FakeModel::swap([$read, function () {
        Turns::breakInserts('assistant_turn_steps', 'model_reply');

        return Reply::withText('Tady to je.');
    }]);
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Co vím o Dvořákovi?']);
    expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    [$before] = RecordTools::results($crashed);
    Memories::forget($scene->company, $code);
    Memories::remember($scene->company, 'Dvořák platí hotově.', 'person', $dvorak->customerId);
    $resumed = FakeModel::swap([Reply::withText('Tady to je.')]);
    TradesmanTurns::run($scene);
    $after = ReplyTurns::toolResult($resumed, 'call_read')->content;
    $recalled = DB::connection(Connections::OWNER)->table('assistant_turn_steps')->where('kind', 'tool_result')->pluck('recalled')->all();

    expect(array_column(touchedMemoryBlock($before['text'])['lines'] ?? [], 'text'))->toBe(['Kód od branky je 4521.', 'U Dvořáků zvonit dvakrát.'])
        // Totéž co napoprvé: nová paměť nepřibyla, zapomenutá už nezazní.
        ->and($after)->toContain('U Dvořáků zvonit dvakrát.')->not->toContain('Kód od branky')->not->toContain('platí hotově')
        // Výsledek se neuložil podruhé a krok po zapomenutí žádný text nedrží.
        ->and($recalled)->toHaveCount(1)
        ->and(json_decode((string) $recalled[0], true))->toEqual(['about' => [$person], 'memories' => [$code, $bell], 'omitted' => 0])
        ->and(touchedMemorySteps($scene))->not->toContain('Kód od branky');
});

it('obnovený tah k výsledku, u kterého se nic nevybavilo, nepřiloží nic ani potom', function () {
    $scene = Appointments::scene();
    $dvorak = RecordTools::customer($scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    $person = "people/{$dvorak->customerId}";
    $read = fn (string $address, string $id): ToolCall => new ToolCall($id, GetRecordTool::NAME, json_encode(['address' => $address], JSON_THROW_ON_ERROR));

    // Člověk, o kterém Bára nic neví, a záznam, který není; tah spadne na zápisu další odpovědi modelu.
    touchedMemoryKnown('člověk z přípravy testu: Bára ho má z hledání, test hlídá obnovený tah bez vybavené paměti', $dvorak->customerId);
    BlindFake::knows(TOUCHED_MEMORY_MISSING, 'schválně adresa, která nikoho neurčuje: test hlídá, že k ní nic nepřiloží');
    FakeModel::swap([new Reply([$read($person, 'call_plain'), $read('people/'.TOUCHED_MEMORY_MISSING, 'call_missing')], StopReason::ToolCall), function () {
        Turns::breakInserts('assistant_turn_steps', 'model_reply');

        return Reply::withText('Tady to je.');
    }]);
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Co vím o Dvořákovi?']);
    expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Memories::remember($scene->company, 'Dvořák platí hotově.', 'person', $dvorak->customerId);
    $resumed = FakeModel::swap([Reply::withText('Tady to je.')]);
    TradesmanTurns::run($scene);
    $results = ReplyTurns::toolResults($resumed);
    $recalled = DB::connection(Connections::OWNER)->table('assistant_turn_steps')->where('kind', 'tool_result')->orderBy('seq')->pluck('recalled')->all();

    expect(array_column($results, 'toolCallId'))->toBe(['call_plain', 'call_missing'])
        ->and(implode("\n", array_column($results, 'content')))->toContain('Jan Dvořák')->not->toContain('Co si pamatuješ')->not->toContain('platí hotově')
        // Na Dvořáka řeč přišla, i když o něm Bára nic nevěděla; záznam, který není, se netýká nikoho.
        ->and(json_decode((string) $recalled[0], true))->toEqual(['about' => [$person], 'memories' => [], 'omitted' => 0])
        ->and($recalled[1])->toBeNull();
});

it('proveď a oznam u povolené oblasti: výsledek, který se týká člověka, Báře vybaví, co o něm ví (review #1270 L1)', function () {
    GrantedAreas::install(true);
    $scene = Appointments::scene();
    $dvorak = RecordTools::customer($scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    Memories::remember($scene->company, 'U Dvořáků zvonit dvakrát.', 'person', $dvorak->customerId);
    touchedMemoryTool(CommitToCustomer::class);
    touchedMemoryAddresses(["people/{$dvorak->customerId}"]);

    [$done] = touchedMemoryAsk($scene, [[TOUCHED_MEMORY_TOOL, []]]);

    expect(Turns::steps($scene->company))->toContain('gate_decision:execute_and_notify')
        ->and(array_column(touchedMemoryBlock($done['text'])['lines'] ?? [], 'text'))->toBe(['U Dvořáků zvonit dvakrát.']);
});

/** Výsledek testovacího nástroje s adresou záznamu, který nese peníze, ale bez částky. */
const TOUCHED_MEMORY_MONEY_RESULT = '{"source":"touch_records","body":{"address":"invoices/019a0000-0000-7000-8000-000000000001"}}';

/**
 * Text posledního výsledku nástroje v `$prompt`, jak ho každý překladač pošle poskytovateli.
 *
 * @return list<string>
 */
function touchedMemorySent(Prompt $prompt): array
{
    $images = Images::fromConfig();
    $plain = new Prompt('', $prompt->messages, 'test');
    $body = fn (Translator $translator): array => json_decode($translator->request($plain)->body, true, flags: JSON_THROW_ON_ERROR);

    return [
        array_last(array_last($body(new AnthropicTranslator('claude-haiku-5-5', 1024, $images))['messages'])['content'])['content'],
        array_last($body(new OpenAiTranslator('gpt-6-luna', 1024, $images))['input'])['output'],
        array_last($body(new ChatTranslator('mistral-small-2603', 1024, $images))['messages'])['content'],
    ];
}

/** Rozhovor, jak by ho uložil kód před #2377: vzpomínka i věta jádra jsou součást `content` a klíč `notes` chybí. */
function touchedMemoryOldRecord(Prompt $prompt, string $text): Prompt
{
    $record = json_decode(Codec::toCanonical($prompt), flags: JSON_THROW_ON_ERROR);
    $block = array_last(array_last($record->messages)->content);
    $block->content = $text;
    unset($block->notes);

    return Codec::promptFromCanonical(json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
}

it('vzpomínka s částkou a věta jádra u výsledku s penězi: model dostane doslova tentýž text a kontrola vzpomínku zvlášť s původem, i v obnoveném tahu; starý záznam čte jako dřív', function (bool $crashes) {
    $scene = Appointments::scene();
    $dvorak = RecordTools::customer($scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    $memory = Memories::id(Memories::remember($scene->company, 'Dvořákovi jsme počítali 450 Kč za metr.', 'person', $dvorak->customerId, actor: $scene->tradesman()));
    touchedMemoryTool();
    touchedMemoryAddresses(["people/{$dvorak->customerId}"]);
    app()->instance('test.touched_text', TOUCHED_MEMORY_MONEY_RESULT);
    TradesmanTurns::scriptedChecks();
    // Useknutá odpověď: za poslední výsledek přijde i věta jádra.
    $cut = new Reply([new ToolCall('call_touch', TOUCHED_MEMORY_TOOL, '{}')], StopReason::MaxTokens);
    $answer = [Reply::withText('Dvořák má fakturu.'), ReplyTurns::checkPasses()];

    if ($crashes) {
        FakeModel::swap([$cut, function () {
            Turns::breakInserts('assistant_turn_steps', 'model_reply');

            return Reply::withText('Dvořák má fakturu.');
        }]);
        Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Co je u Dvořáka?']);
        expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class);
        Turns::repairInserts();
        $model = FakeModel::swap($answer);
        TradesmanTurns::run($scene);
    } else {
        $model = TradesmanTurns::ask($scene, 'Co je u Dvořáka?', [$cut, ...$answer]);
    }

    $line = json_encode([
        'address' => "memories/{$memory}",
        'about' => 'Jan Dvořák',
        'about_address' => "people/{$dvorak->customerId}",
        'text' => 'Dvořákovi jsme počítali 450 Kč za metr.',
        'from' => 'řekl ti to přímo ten, s kým teď mluvíš, 10. 11. 2026',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $text = TOUCHED_MEMORY_MONEY_RESULT."\n\n".TOUCHED_MEMORY_HEADING."\n".$line."\n\n".UnfinishedReply::CUT_NOTICE;
    // Kontrola: výsledek nástroje, zvlášť vzpomínka s větou o původu; rada jádra nic nedokládá, tak ji nedostane (#2378).
    $evidence = [['tool' => TOUCHED_MEMORY_TOOL, 'input' => [], 'result' => TOUCHED_MEMORY_MONEY_RESULT, 'recalled' => TOUCHED_MEMORY_HEADING."\n".$line]];
    // Záznam uložený před #2377 má vzpomínku slepenou ve výsledku: kód ji neodděluje.
    $oldEvidence = [['tool' => TOUCHED_MEMORY_TOOL, 'input' => [], 'result' => $text]];
    $prompts = $model->prompts();
    $check = array_last($prompts);
    $prompt = $prompts[count($prompts) - 2];
    $old = touchedMemoryOldRecord($prompt, $text);
    $result = array_last($prompt->messages)->content[0];
    $turn = CompanyContext::run($scene->company->id, fn () => TurnRecord::query()->where('mode', AssistantMode::Tradesman)->sole()->turn());
    $message = ReplyTurns::firstMessage($check);

    // Výsledek nástroje je čistý a původ každé poznámky je u ní, i po uložení a načtení.
    expect($result->content)->toBe(TOUCHED_MEMORY_MONEY_RESULT)
        ->and($result->notes)->toBe([['origin' => ToolResult::RECALLED, 'text' => TOUCHED_MEMORY_HEADING."\n".$line], ['origin' => ToolResult::CORE, 'text' => UnfinishedReply::CUT_NOTICE]])
        ->and(Codec::promptFromCanonical(Codec::toCanonical($prompt))->messages)->toEqual($prompt->messages);

    // Záznam s penězi kód pozná i se vzpomínkou u výsledku: kontrola běžela.
    expect($model->remaining())->toBe(0)
        ->and($check->purpose)->toBe(ConversationAnswerCheck::NAME)
        ->and(json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR)['results'])->toBe($evidence)
        ->and(touchedMemorySent($prompt))->toBe([$text, $text, $text])
        ->and(touchedMemorySent(Codec::promptFromCanonical(Codec::toCanonical($prompt))))->toBe([$text, $text, $text])
        ->and(touchedMemorySent($old))->toBe([$text, $text, $text])
        ->and(app(CheckFacts::class)->results(new RestoredTurn($turn, app(TurnJournal::class), fn (): Prompt => $old)))->toBe($oldEvidence);
})->with(['celý tah' => false, 'obnovený tah' => true]);
