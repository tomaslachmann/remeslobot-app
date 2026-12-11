<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\PersonContact\PersonContactTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Drawer\Records\RecordAddress;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\Outbound;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Vybavení u hledání, výpisu, kontaktu a konceptu zprávy (#933, návrh vybavování v #285): každý
 * z těch nástrojů řekne, kterých lidí a zakázek se jeho výsledek týká, a Báře se k němu vybaví,
 * co o nich ví. Nástroj sám paměť nečte. Výsledek o víc než třech lidech a zakázkách nepřikládá nic.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-10 08:00'));
    Queue::fake();
    $this->scene = Appointments::scene();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

const MEMORY_ON_TOUCH_HEADING = 'Co si pamatuješ';

const MEMORY_ON_TOUCH_INSTRUCTION = 'Napiš Dvořákovi, že přijdu ráno.';

const MEMORY_ON_TOUCH_MESSAGE = 'Řemeslník přijde ráno.';

/** Člověk, který firmě napsal, takže mu jde napsat zpátky; vrátí jeho ID. */
function memoryOnTouchWriter(Appointments $scene, string $name, string $phone): string
{
    $person = People::create($scene->company, $name, $phone);
    Rooms::sms($scene->company, $phone, 'Kdy dorazíte?');
    Turns::drainEvents();

    return $person;
}

/** @return array<int, mixed> co nesou uložené výsledky nástrojů v kroku tahu */
function memoryOnTouchRecalled(Appointments $scene): array
{
    return array_map(fn (mixed $recalled) => json_decode((string) $recalled, true), DB::connection(Connections::OWNER)->table('assistant_turn_steps')->where('company_id', $scene->company->id)->where('kind', 'tool_result')->orderBy('seq')->pluck('recalled')->all());
}

/**
 * Řádky paměti přiložené k výsledku nástroje.
 *
 * @return list<array<string, string>>
 */
function memoryOnTouchLines(string $result): array
{
    $lines = array_filter(explode("\n", $result), fn (string $line) => str_starts_with($line, '{"address"'));

    return array_values(array_map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
}

/** Tah „Napiš Dvořákovi“: výsledek `draft_customer_message`, jak ho dostal model. */
function memoryOnTouchDraft(Appointments $scene, array $input): string
{
    $call = fn () => Reply::withToolCall(DraftCustomerMessageTool::NAME, [...$input, 'claims' => TradesmanTurns::saidClaims($scene)], id: 'call_draft');
    $model = TradesmanTurns::ask($scene, MEMORY_ON_TOUCH_INSTRUCTION, [$call, TradesmanTurns::checkPassesOr(Reply::withText('Máš to ke schválení.')), Reply::withText('Máš to ke schválení.')]);

    return RecordTools::results($model)[0]['text'];
}

it('search_records: k nalezenému člověku a jeho zakázce se Báře vybaví, co o nich ví, o nikom jiném nic', function () {
    $dvorak = RecordTools::customer($this->scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    $novak = RecordTools::customer($this->scene, 'Adam Novák', '+420777000001', 'Kotel Dejvice');
    Memories::remember($this->scene->company, 'Zvonit dvakrát.', 'person', $dvorak->customerId);
    Memories::remember($this->scene->company, 'Klíče jsou pod rohožkou.', 'job', $dvorak->jobId);
    Memories::remember($this->scene->company, 'Novák chce kotel do Vánoc.', 'person', $novak->customerId);

    $found = RecordTools::ask($this->scene, SearchRecordsTool::NAME, ['query' => 'Dvořák']);

    expect(array_column(RecordTools::body(explode("\n\n", $found['text'])[0])['items'], 'address'))->toEqualCanonicalizing(["people/{$dvorak->customerId}", "jobs/{$dvorak->jobId}"])
        ->and($found['text'])->toContain(MEMORY_ON_TOUCH_HEADING)->toContain('Zvonit dvakrát.')->toContain('Klíče jsou pod rohožkou.')
        ->not->toContain('Novák chce kotel');
});

it('search_records nad čtyřmi lidmi je seznam: řádky přijdou, paměť ne', function () {
    foreach (range(1, 4) as $n) {
        $person = People::create($this->scene->company, "Vrána {$n}", "+42077700010{$n}");
        Memories::remember($this->scene->company, "Věc {$n}.", 'person', $person);
    }

    $found = RecordTools::ask($this->scene, SearchRecordsTool::NAME, ['query' => 'Vrána', 'kinds' => ['people']]);

    expect(RecordTools::body($found['text'])['items'])->toHaveCount(4)
        ->and($found['text'])->not->toContain(MEMORY_ON_TOUCH_HEADING);
});

it('list_records: zakázky jednoho člověka vybaví, co o nich ví; nad třemi nic', function () {
    $dvorak = RecordTools::customer($this->scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    Memories::remember($this->scene->company, 'Klíče jsou pod rohožkou.', 'job', $dvorak->jobId);
    $novak = RecordTools::customer($this->scene, 'Adam Novák', '+420777000001', 'Kotel Dejvice');
    Memories::remember($this->scene->company, 'Novák chce kotel do Vánoc.', 'job', $novak->jobId);
    foreach (['Bojler', 'Radiátory', 'Komín'] as $title) {
        Jobs::create($this->scene->company, $novak->customerId, $title);
    }

    BlindFake::knows($dvorak->customerId, 'člověk z přípravy testu; Bára ho má z dřívějšího hledání, test hlídá, co se vybaví k řádkům');
    BlindFake::knows($novak->customerId, 'člověk z přípravy testu; Bára ho má z dřívějšího hledání, test hlídá, co se vybaví k řádkům');
    $one = RecordTools::ask($this->scene, ListRecordsTool::NAME, ['kind' => 'jobs', 'filters' => ['person_id' => $dvorak->customerId]]);
    $four = RecordTools::ask($this->scene, ListRecordsTool::NAME, ['kind' => 'jobs', 'filters' => ['person_id' => $novak->customerId]]);

    expect($one['text'])->toContain('Klíče jsou pod rohožkou.')
        ->and(RecordTools::body($four['text'])['items'])->toHaveCount(4)
        ->and($four['text'])->not->toContain(MEMORY_ON_TOUCH_HEADING);
});

it('list_records paměti: Bára si vzpomněla sama, k řádkům se nic dalšího nevybavuje', function () {
    $dvorak = RecordTools::customer($this->scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    Memories::remember($this->scene->company, 'U Dvořáků zvonit dvakrát.', 'person', $dvorak->customerId);

    $listed = RecordTools::ask($this->scene, ListRecordsTool::NAME, ['kind' => 'memories']);

    expect($listed['text'])->toContain('U Dvořáků zvonit dvakrát.')->not->toContain(MEMORY_ON_TOUCH_HEADING);
});

it('hledání a výpis jen řeknou, čeho se dotkly; paměť sám nástroj nečte', function () {
    $dvorak = RecordTools::customer($this->scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    Memories::remember($this->scene->company, 'U Dvořáků zvonit dvakrát.', 'person', $dvorak->customerId);
    $run = RecordTools::run($this->scene, AssistantMode::Tradesman, $this->scene->assistantFor());
    $addresses = fn (array $touched) => array_map(fn (RecordAddress $address) => $address->toString(), $touched);

    $found = RecordTools::call($run, SearchRecordsTool::NAME, ['query' => 'Dvořák', 'kinds' => ['people']]);
    $listed = RecordTools::call($run, ListRecordsTool::NAME, ['kind' => 'jobs', 'filters' => ['person_id' => $dvorak->customerId]]);

    expect($addresses($found->touched))->toBe(["people/{$dvorak->customerId}"])
        ->and($found->text)->not->toContain('zvonit')
        ->and($addresses($listed->touched))->toBe(["jobs/{$dvorak->jobId}"])
        ->and($listed->text)->not->toContain('zvonit');
});

it('hledání řekne, čeho se dotklo, v pořadí řádků výsledku', function () {
    foreach (range(1, 3) as $n) {
        People::create($this->scene->company, "Vrána {$n}", "+42077700010{$n}");
    }
    $run = RecordTools::run($this->scene, AssistantMode::Tradesman, $this->scene->assistantFor());

    $found = RecordTools::call($run, SearchRecordsTool::NAME, ['query' => 'Vrána', 'kinds' => ['people']]);

    expect(array_map(fn (RecordAddress $address) => $address->toString(), $found->touched))
        ->toBe(array_column(RecordTools::body(explode("\n\n", $found->text)[0])['items'], 'address'))
        ->toHaveCount(3);
});

it('search_records: vlastní postřeh, který je i řádkem výsledku, má v bloku svůj původ, aby ho Bára neřekla jako fakt', function () {
    $dvorak = RecordTools::customer($this->scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    $noticed = Memories::id(Memories::remember($this->scene->company, 'Dvořákovi asi kape baterie.', 'person', $dvorak->customerId, origin: 'observed'));

    $found = RecordTools::ask($this->scene, SearchRecordsTool::NAME, ['query' => 'Dvořák']);
    $lines = memoryOnTouchLines($found['text']);

    expect(array_column(RecordTools::body(explode("\n\n", $found['text'])[0])['items'], 'address'))->toContain("memories/{$noticed}")
        ->and(array_column($lines, 'address'))->toBe(["memories/{$noticed}"])
        ->and($lines[0]['from'] ?? null)->toBe('tvůj vlastní postřeh, nikdo ti to neřekl, neověřeno, řekni to jako domněnku, 10. 11. 2026');
});

it('search_records s limitem: do tří se počítají řádky výsledku, ne všechny shody', function () {
    foreach (range(1, 4) as $n) {
        Memories::remember($this->scene->company, "Věc {$n}.", 'person', People::create($this->scene->company, "Vrána {$n}", "+42077700010{$n}"));
    }

    $found = RecordTools::ask($this->scene, SearchRecordsTool::NAME, ['query' => 'Vrána', 'kinds' => ['people'], 'limit' => 2]);

    expect(RecordTools::body(explode("\n\n", $found['text'])[0])['count'])->toBe(4)
        ->and(array_column(memoryOnTouchLines($found['text']), 'text'))->toEqualCanonicalizing(['Věc 1.', 'Věc 2.']);
});

it('list_records: další stránka je čtení seznamu a nepřiloží nic, i když je krátká', function () {
    $novak = RecordTools::customer($this->scene, 'Adam Novák', '+420777000001', 'Kotel Dejvice');
    $older = Jobs::create($this->scene->company, $novak->customerId, 'Bojler');
    Memories::remember($this->scene->company, 'Kotel do Vánoc.', 'job', $novak->jobId);
    Memories::remember($this->scene->company, 'Bojler v komoře.', 'job', $older);
    $filters = ['person_id' => $novak->customerId];
    BlindFake::knows($novak->customerId, 'člověk z přípravy testu; Bára ho má z dřívějšího hledání, test hlídá, co se vybaví k řádkům');

    $first = RecordTools::ask($this->scene, ListRecordsTool::NAME, ['kind' => 'jobs', 'filters' => $filters, 'limit' => 1]);
    $cursor = RecordTools::body(explode("\n\n", $first['text'])[0])['next_cursor'];
    BlindFake::knows($cursor, 'kurzor z výsledku předchozí zprávy; další stránka je samostatný tah, kurzor z paměti bere ToolMemoryDrawerTest');
    $next = RecordTools::ask($this->scene, ListRecordsTool::NAME, ['kind' => 'jobs', 'filters' => $filters, 'limit' => 1, 'cursor' => $cursor]);

    expect($first['text'])->toContain(MEMORY_ON_TOUCH_HEADING)
        ->and(RecordTools::body($next['text'])['items'])->toHaveCount(1)
        ->and($next['text'])->not->toContain(MEMORY_ON_TOUCH_HEADING);
});

it('kandidáti a pak znovu s person_id: co se vybavilo u kandidátů, se v tahu nezopakuje', function () {
    $first = RecordTools::customer($this->scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    RecordTools::customer($this->scene, 'Jan Dvořák', '+420777000005', 'Kotel Dejvice');
    Memories::remember($this->scene->company, 'Ten z Vinohrad.', 'person', $first->customerId);

    $model = TradesmanTurns::ask($this->scene, 'Jaký má Dvořák telefon?', [
        Reply::withToolCall(PersonContactTool::NAME, ['name' => 'Jan Dvořák'], id: 'call_name'),
        Reply::withToolCall(PersonContactTool::NAME, ['name' => 'Jan Dvořák', 'person_id' => $first->customerId], id: 'call_id'),
        Reply::withText('Tady je.'),
    ]);
    [$candidates, $contact] = RecordTools::results($model);

    expect($candidates['text'])->toContain('Ten z Vinohrad.')
        ->and(RecordTools::body($contact['text'])['name'])->toBe('Jan Dvořák')
        ->and($contact['text'])->not->toContain('Ten z Vinohrad.');
});

it('hledání z lišty v Šuplíku: u výsledku se Báře vybaví totéž jako v rozhovoru', function () {
    $dvorak = RecordTools::customer($this->scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    Memories::remember($this->scene->company, 'Zvonit dvakrát.', 'person', $dvorak->customerId);
    DrawerSearches::ask($this->scene, 'Kde je Dvořák?');

    $model = FakeModel::swap([Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Dvořák', 'kinds' => ['people']], id: 'call_search'), Reply::withText('Dvořáka máš v lidech.')]);
    DrawerSearches::runTurn($this->scene);

    expect(array_column(memoryOnTouchLines(RecordTools::results($model)[0]['text']), 'about_address', 'text'))->toBe(['Zvonit dvakrát.' => "people/{$dvorak->customerId}"]);
});

it('get_person_contact: u kontaktu se vybaví, co Bára o člověku ví; nástroj sám jen řekne o kom', function () {
    $dvorak = RecordTools::customer($this->scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    Memories::remember($this->scene->company, 'Ráno nevolat, spí po noční.', 'person', $dvorak->customerId);

    $contact = RecordTools::ask($this->scene, PersonContactTool::NAME, ['name' => 'Jan Dvořák']);
    $direct = RecordTools::call(RecordTools::run($this->scene, AssistantMode::Tradesman, $this->scene->assistantFor()), PersonContactTool::NAME, ['name' => 'Jan Dvořák']);

    expect(RecordTools::body(explode("\n\n", $contact['text'])[0])['name'])->toBe('Jan Dvořák')
        ->and($contact['text'])->toContain(MEMORY_ON_TOUCH_HEADING)->toContain('Ráno nevolat, spí po noční.')
        ->and(array_map(fn (RecordAddress $address) => $address->toString(), $direct->touched))->toBe(["people/{$dvorak->customerId}"])
        ->and($direct->text)->not->toContain('Ráno nevolat');
});

it('get_person_contact: kandidáti na výběr jsou ti, o kterých je řeč; nikdo takový a šest shod nevybaví nic', function () {
    $first = RecordTools::customer($this->scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    $second = RecordTools::customer($this->scene, 'Jan Dvořák', '+420777000005', 'Kotel Dejvice');
    Memories::remember($this->scene->company, 'Ten z Vinohrad.', 'person', $first->customerId);
    Memories::remember($this->scene->company, 'Ten z Dejvic.', 'person', $second->customerId);
    foreach (range(1, 6) as $n) {
        Memories::remember($this->scene->company, "Věc {$n}.", 'person', People::create($this->scene->company, "Vrána {$n}", "+42077700010{$n}"));
    }

    $candidates = RecordTools::ask($this->scene, PersonContactTool::NAME, ['name' => 'Jan Dvořák']);
    $nobody = RecordTools::ask($this->scene, PersonContactTool::NAME, ['name' => 'Nikdo Takový']);
    $many = RecordTools::ask($this->scene, PersonContactTool::NAME, ['name' => 'Vrána']);

    $ids = array_column(RecordTools::body(explode("\n\n", $candidates['text'])[0])['candidates'], 'person_id');
    $lines = memoryOnTouchLines($candidates['text']);

    expect($ids)->toEqualCanonicalizing([$first->customerId, $second->customerId])
        // Stejné jméno: ke kterému kandidátovi věta patří, řekne adresa.
        ->and(array_column($lines, 'about'))->toBe(['Jan Dvořák', 'Jan Dvořák'])
        ->and(array_column($lines, 'about_address', 'text'))->toEqual(['Ten z Vinohrad.' => "people/{$first->customerId}", 'Ten z Dejvic.' => "people/{$second->customerId}"])
        ->and($nobody['text'])->not->toContain(MEMORY_ON_TOUCH_HEADING)
        ->and(RecordTools::body(explode("\n\n", $many['text'])[0])['candidates'])->toHaveCount(5)
        ->and($many['text'])->not->toContain(MEMORY_ON_TOUCH_HEADING);
});

it('„Napiš Dvořákovi, že přijdu ráno“ s pamětí „ráno nevolat“: paměť je u výsledku konceptu, krok nese jen odkazy', function () {
    $dvorak = memoryOnTouchWriter($this->scene, 'Jan Dvořák', '+420777000004');
    $memory = Memories::id(Memories::remember($this->scene->company, 'Ráno nevolat, spí po noční.', 'person', $dvorak));

    $result = memoryOnTouchDraft($this->scene, ['name' => 'Jan Dvořák', 'text' => MEMORY_ON_TOUCH_MESSAGE]);

    expect($result)->toStartWith(DraftCustomerMessageTool::READY)->toContain(MEMORY_ON_TOUCH_HEADING)->toContain('Ráno nevolat, spí po noční.')
        ->and(memoryOnTouchRecalled($this->scene))->toEqual([['about' => ["people/{$dvorak}"], 'memories' => [$memory], 'omitted' => 0]]);
});

it('obnovený tah po pádu před zápisem výsledku: příjemce je z karty, paměť se vybaví, i když se člověk přejmenoval', function () {
    $dvorak = memoryOnTouchWriter($this->scene, 'Jan Dvořák', '+420777000004');
    Memories::remember($this->scene->company, 'Ráno nevolat, spí po noční.', 'person', $dvorak);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    $call = fn () => Reply::withToolCall(DraftCustomerMessageTool::NAME, ['name' => 'Jan Dvořák', 'text' => MEMORY_ON_TOUCH_MESSAGE, 'claims' => TradesmanTurns::saidClaims($this->scene)], id: 'call_draft');
    expect(fn () => TradesmanTurns::ask($this->scene, MEMORY_ON_TOUCH_INSTRUCTION, [$call, ReplyTurns::checkPasses()]))->toThrow(TurnFailed::class);

    Turns::repairInserts();
    DB::connection(Connections::OWNER)->table('persons')->where('id', $dvorak)->update(['display_name' => 'Jan Svoboda']);
    $resumed = FakeModel::swap([Reply::withText('Máš to ke schválení.')]);
    TradesmanTurns::run($this->scene);

    expect(array_last($resumed->prompts()[0]->messages)->content[0]->content)->toStartWith(DraftCustomerMessageTool::READY)->toContain('Ráno nevolat, spí po noční.')
        ->and(memoryOnTouchRecalled($this->scene)[0]['about'] ?? null)->toBe(["people/{$dvorak}"]);
});

it('koncept bez karty: u kandidátů i u člověka, kterému nejde napsat, se vybaví, co o nich Bára ví; nikdo takový nic', function () {
    $dvorak = memoryOnTouchWriter($this->scene, 'Jan Dvořák', '+420777000004');
    $novak = People::create($this->scene->company, 'Adam Novák', '+420777000001');
    // Bez kontaktu: se zapsaným číslem by mu zpráva šla i bez rozhovoru (#1926); testovací e-mail doručí komukoli.
    People::unreachable($novak);
    TestTransport::$reaches = false;
    Memories::remember($this->scene->company, 'Ráno nevolat, spí po noční.', 'person', $dvorak);
    Memories::remember($this->scene->company, 'Novák chce kotel do Vánoc.', 'person', $novak);

    $candidates = memoryOnTouchDraft($this->scene, ['name' => 'Dvořák', 'text' => MEMORY_ON_TOUCH_MESSAGE]);
    $unreachable = memoryOnTouchDraft($this->scene, ['name' => 'Adam Novák', 'text' => MEMORY_ON_TOUCH_MESSAGE]);
    $nobody = memoryOnTouchDraft($this->scene, ['name' => 'Nikdo Takový', 'text' => MEMORY_ON_TOUCH_MESSAGE]);

    expect($candidates)->toContain('Ráno nevolat, spí po noční.')->toContain(DraftCustomerMessageTool::AFTER_CANDIDATES)
        ->and($unreachable)->toStartWith(DraftCustomerMessageTool::UNREACHABLE)->toContain('Novák chce kotel do Vánoc.')
        ->and($nobody)->not->toContain(MEMORY_ON_TOUCH_HEADING);
});
