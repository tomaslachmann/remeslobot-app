<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\Notebook\NotebookTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;

/*
 * Zápisník z rozhovoru, nástroj `notebook` celou cestou tahu řemeslníka (#299, story #70 UC-1, UC-2, UC-3, UC-5).
 * Tabulka chování z ticketu je tu řádek po řádku: „na nákup silikon“ zapíše a nechá krok v deníku, totéž znovu
 * nic nového, „lepidlo mám“ odškrtne, „silikon zruš“ zruší (stav, ne smazání), zakázka jiné firmy se odmítne.
 * Model je falešný, zákazníkovi nic neodchází.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
    BlindFake::knows($this->scene->customerId, 'zákazník scény z přípravy testu; Bára ho má z hledání, test ten krok vynechává');
    BlindFake::knows($this->scene->jobId, 'zakázka scény z přípravy testu; Bára ji má z hledání, test ten krok vynechává');

    /** Jeden tah řemeslníka s voláním nástroje; vrátí [text, chyba] výsledku. Každý tah má jinou větu: klíč zápisu je z věty. */
    $this->call = function (array $input, ?string $said = null): array {
        $call = Reply::withToolCall(NotebookTool::NAME, [
            'entry_id' => null, 'list' => 'Nákup', 'text' => null, 'quantity' => null, 'unit' => null, 'job_id' => null, 'from_quote' => false, 'state' => 'open', ...$input,
        ], id: 'call_'.Str::random(6));

        return ReplyTurns::results(TradesmanTurns::ask($this->scene, $said ?? 'Věta '.Str::random(8), [$call, Reply::withText('Hotovo.')]))[0];
    };
    $this->entries = fn (): array => CompanyContext::run($this->scene->company->id, fn () => NotebookEntry::query()->orderBy('created_at')->orderBy('id')
        ->get()->map(fn (NotebookEntry $entry) => [$entry->list, $entry->text, $entry->state])->all());
    $this->changes = fn (): array => CompanyContext::run($this->scene->company->id, fn () => AssistantStep::query()->whereNotNull('result->change')->orderBy('created_at')->get()
        ->map(fn (AssistantStep $step) => $step->result['change'])->all());
    $this->first = fn (): string => CompanyContext::run($this->scene->company->id, fn () => NotebookEntry::query()->orderBy('created_at')->firstOrFail()->id);
});

afterEach(fn () => Turns::repairInserts());

it('„na nákup silikon“: záznam je otevřený v seznamu Nákup, krok v deníku, zákazníkovi nic neodešlo', function () {
    [$text, $error] = ($this->call)(['text' => 'silikon'], 'Na nákup silikon.');

    expect($error)->toBeFalse()
        ->and($text)->toStartWith('Zapsáno.')->toContain('"text":"silikon"')->toContain('"list":"Nákup"')->toContain('"state":"open"')->toContain('Seznamy v Zápisníku: Nákup.')
        ->and(($this->entries)())->toBe([['Nákup', 'silikon', 'open']])
        ->and(($this->changes)())->toBe(['notebook_entry_added'])
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0);
});

it('množství a jednotka jdou strukturovaně, zakázka a původ z nabídky se uloží', function () {
    [$text, $error] = ($this->call)(['text' => 'kartuše silikonu', 'quantity' => 2, 'unit' => 'piece', 'job_id' => $this->scene->jobId, 'from_quote' => true]);
    $row = CompanyContext::run($this->scene->company->id, fn () => NotebookEntry::query()->sole());

    expect($error)->toBeFalse()
        ->and($text)->toContain('"amount":"2 ks"')
        ->and([$row->job_id, $row->origin, (float) $row->quantity])->toBe([$this->scene->jobId, 'quote', 2.0]);
});

it('stejná otevřená položka znovu: nic nového a Bára to ví, krok přibyl jen jeden', function () {
    ($this->call)(['text' => 'silikon']);

    [$text, $error] = ($this->call)(['text' => 'Silikon', 'list' => 'nákup']);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith('Tahle věc už v seznamu otevřená je')
        ->and(($this->entries)())->toBe([['Nákup', 'silikon', 'open']])
        ->and(($this->changes)())->toBe(['notebook_entry_added']);
});

it('stejná otevřená věc s jiným množstvím: záznam zůstane původní a Bára dostane, že množství je jiné, aby se zeptala', function () {
    ($this->call)(['text' => 'silikon', 'quantity' => 2, 'unit' => 'piece']);

    [$other, $error] = ($this->call)(['text' => 'silikon', 'quantity' => 5, 'unit' => 'piece']);
    [$same] = ($this->call)(['text' => 'silikon', 'quantity' => 2, 'unit' => 'piece']);
    [$noAmount] = ($this->call)(['text' => 'silikon']);
    $row = CompanyContext::run($this->scene->company->id, fn () => NotebookEntry::query()->sole());

    expect($error)->toBeFalse()
        ->and($other)->toStartWith('Tahle věc už v seznamu otevřená je, ale s jiným množstvím')->toContain('"amount":"2 ks"')->toContain('zeptej se')
        ->and($same)->toStartWith('Tahle věc už v seznamu otevřená je, nic nového')
        ->and($noAmount)->toStartWith('Tahle věc už v seznamu otevřená je, nic nového')
        ->and((float) $row->quantity)->toBe(2.0)
        ->and(($this->changes)())->toBe(['notebook_entry_added']);
});

it('hotovo, otevřeno, hotovo v jedné zprávě projde celé: klíč třetího volání není klíč prvního', function () {
    ($this->call)(['text' => 'lepidlo']);
    $id = ($this->first)();
    BlindFake::knows($id, 'záznam z přípravy testu; Bára ho má z výsledku zápisu, test ten krok vynechává');
    $change = fn (string $state) => ($this->call)(['entry_id' => $id, 'list' => null, 'state' => $state], 'Lepidlo: hotovo, ne, hotovo.');

    $change('done');
    $change('open');
    [$text] = $change('done');

    expect($text)->toStartWith('Stav záznamu je změněný.')
        ->and(($this->entries)())->toBe([['Nákup', 'lepidlo', 'done']])
        ->and(($this->changes)())->toBe(['notebook_entry_added', 'notebook_entry_done', 'notebook_entry_reopened', 'notebook_entry_done']);
});

it('vrácení záznamu, který už je znovu otevřený jinde, se odmítne s radou a nic se nezmění', function () {
    ($this->call)(['text' => 'silikon']);
    $id = ($this->first)();
    BlindFake::knows($id, 'záznam z přípravy testu; Bára ho má z výsledku zápisu, test ten krok vynechává');
    ($this->call)(['entry_id' => $id, 'list' => null, 'state' => 'done'], 'Silikon mám.');
    ($this->call)(['text' => 'silikon'], 'Na nákup silikon znovu.');

    [$text, $error] = ($this->call)(['entry_id' => $id, 'list' => null, 'state' => 'open'], 'Vrať ten první silikon.');

    expect($error)->toBeTrue()
        ->and($text)->toContain('už v seznamu otevřená je')
        ->and(($this->entries)())->toBe([['Nákup', 'silikon', 'done'], ['Nákup', 'silikon', 'open']]);
});

it('zákazník nástroj Zápisníku nemá, řemeslník ano', function () {
    $names = fn (AssistantMode $mode): array => array_map(fn ($tool) => $tool->name(), app(TurnTools::class)->forMode($mode));

    expect($names(AssistantMode::Customer))->not->toContain(NotebookTool::NAME)
        ->and($names(AssistantMode::Phone))->not->toContain(NotebookTool::NAME)
        ->and($names(AssistantMode::Tradesman))->toContain(NotebookTool::NAME);
});

it('tentýž zápis z téže zprávy se neprovede podruhé', function () {
    ($this->call)(['text' => 'silikon'], 'Na nákup silikon.');
    ($this->call)(['text' => 'silikon'], 'Na nákup silikon.');

    expect(($this->entries)())->toHaveCount(1)->and(($this->changes)())->toBe(['notebook_entry_added']);
});

it('„lepidlo mám“: záznam je hotový, krok notebook_entry_done; podruhé nic nového a bez dalšího kroku', function () {
    ($this->call)(['text' => 'lepidlo']);
    $id = ($this->first)();
    BlindFake::knows($id, 'záznam z přípravy testu; Bára ho má z výsledku zápisu, test ten krok vynechává');

    [$text, $error] = ($this->call)(['entry_id' => $id, 'list' => null, 'state' => 'done'], 'Lepidlo mám.');
    [$again] = ($this->call)(['entry_id' => $id, 'list' => null, 'state' => 'done'], 'Lepidlo už mám.');

    expect($error)->toBeFalse()
        ->and($text)->toStartWith('Stav záznamu je změněný.')->toContain('"state":"done"')
        ->and($again)->toStartWith('Záznam už v tomhle stavu je')
        ->and(($this->entries)())->toBe([['Nákup', 'lepidlo', 'done']])
        ->and(($this->changes)())->toBe(['notebook_entry_added', 'notebook_entry_done']);
});

it('„silikon zruš“: stav zrušeno, řádek zůstává; vrácení ho otevře, každé s krokem v deníku', function () {
    ($this->call)(['text' => 'silikon']);
    $id = ($this->first)();
    BlindFake::knows($id, 'záznam z přípravy testu; Bára ho má z výsledku zápisu, test ten krok vynechává');

    ($this->call)(['entry_id' => $id, 'list' => null, 'state' => 'cancelled'], 'Silikon zruš.');
    $afterCancel = ($this->entries)();
    ($this->call)(['entry_id' => $id, 'list' => null, 'state' => 'open'], 'Silikon ale potřebuju.');

    expect($afterCancel)->toBe([['Nákup', 'silikon', 'cancelled']])
        ->and(($this->entries)())->toBe([['Nákup', 'silikon', 'open']])
        ->and(($this->changes)())->toBe(['notebook_entry_added', 'notebook_entry_cancelled', 'notebook_entry_reopened']);
});

it('zakázka jiné firmy nebo vymyšlená: nic se nezapíše a Bára dostane radu', function () {
    [$b] = RecordTools::otherCompany($this->scene);
    BlindFake::knows($b->jobId, 'zakázka cizí firmy; test ověřuje, že ji kód odmítne');

    [$text, $error] = ($this->call)(['text' => 'silikon', 'job_id' => $b->jobId]);

    expect($error)->toBeTrue()
        ->and($text)->toBe(NotebookTool::NO_JOB)
        ->and(($this->entries)())->toBe([])
        ->and(($this->changes)())->toBe([]);
});

it('záznam jiné firmy: nenajde se a nezmění', function () {
    [$b] = RecordTools::otherCompany($this->scene);
    $foreign = (string) Str::uuid7();
    CompanyActions::run($b->company, new InsertRow('notebook_entries', ['id' => $foreign, 'company_id' => $b->company->id, 'list' => 'Nákup', 'text' => 'cizí', 'origin' => 'conversation', 'state' => 'open', 'created_at' => now(), 'updated_at' => now()]));
    BlindFake::knows($foreign, 'záznam cizí firmy; test ověřuje, že ho kód odmítne');

    [$text, $error] = ($this->call)(['entry_id' => $foreign, 'list' => null, 'state' => 'done']);

    expect($error)->toBeTrue()
        ->and($text)->toBe(NotebookTool::NO_ENTRY)
        ->and(CompanyContext::run($b->company->id, fn () => NotebookEntry::query()->sole()->state))->toBe('open');
});

it('nový záznam jiný než open a neplatný vstup se odmítne s radou, nic se nezapíše', function (array $input, string $expected) {
    [$text, $error] = ($this->call)($input);

    expect($error)->toBeTrue()
        ->and($text)->toStartWith($expected)
        ->and(($this->entries)())->toBe([]);
})->with([
    'nový hotový' => [['text' => 'silikon', 'state' => 'done'], NotebookTool::NEW_IS_OPEN],
    'prázdný text' => [['text' => ' '], 'Nic se nezapsalo. Záznam potřebuje text'],
    'bez seznamu' => [['text' => 'silikon', 'list' => null], 'Nic se nezapsalo. Seznam potřebuje krátký název'],
    'jednotka bez množství' => [['text' => 'silikon', 'unit' => 'piece'], 'Nic se nezapsalo. Jednotka patří jen k množství.'],
]);

it('záznamy jdou přečíst přes search_records a list_records: otevřené a hotové, zrušené jen filtrem, jiná firma nic nepřidá', function () {
    ($this->call)(['text' => 'silikon']);
    ($this->call)(['text' => 'lepidlo', 'list' => 'Půjčovna']);
    ($this->call)(['text' => 'tmel']);
    $cancelled = CompanyContext::run($this->scene->company->id, fn () => NotebookEntry::query()->where('text', 'tmel')->sole()->id);
    BlindFake::knows($cancelled, 'záznam z přípravy testu; Bára ho má z výsledku zápisu, test ten krok vynechává');
    ($this->call)(['entry_id' => $cancelled, 'list' => null, 'state' => 'cancelled']);
    [$b] = RecordTools::otherCompany($this->scene);
    CompanyActions::run($b->company, new InsertRow('notebook_entries', ['id' => (string) Str::uuid7(), 'company_id' => $b->company->id, 'list' => 'Nákup', 'text' => 'silikon cizí', 'origin' => 'conversation', 'state' => 'open', 'created_at' => now(), 'updated_at' => now()]));
    $titles = fn (array $input): array => array_column(RecordTools::body(RecordTools::ask($this->scene, SearchRecordsTool::NAME, ['kinds' => ['notebook'], ...$input])['text'])['items'], 'title');
    $listed = fn (array $filters): array => array_column(RecordTools::body(RecordTools::ask($this->scene, 'list_records', ['kind' => 'notebook', 'filters' => (object) $filters])['text'])['items'], 'title');

    expect($titles(['query' => 'silikon']))->toBe(['silikon'])
        ->and($titles(['query' => 'tmel']))->toBe([])
        ->and($titles(['query' => 'Půjčovna']))->toBe(['lepidlo'])
        ->and($listed([]))->toBe(['lepidlo', 'silikon'])
        ->and($listed(['list' => 'Nákup']))->toBe(['silikon'])
        ->and($listed(['state' => 'cancelled']))->toBe(['tmel']);
});

it('připomínka (#300): čas a opakování pošle model strukturovaně, záznam je v seznamu, který pojmenoval, a Bára dostane čas v pásmu firmy', function () {
    $when = now()->addDays(3)->setTimezone('Europe/Prague')->setTime(8, 0);

    [$text, $error] = ($this->call)(['list' => 'Připomínky', 'text' => 'záloha na DPH', 'remind_at' => $when->format(DATE_ATOM), 'repeat' => 'monthly', 'repeat_every' => 1, 'repeat_day' => null], 'Každého pátého záloha na DPH.');
    $row = CompanyContext::run($this->scene->company->id, fn () => NotebookEntry::query()->sole());

    expect($error)->toBeFalse()
        ->and($text)->toStartWith('Zapsáno.')->toContain('"remind_at":"'.$when->format('Y-m-d\TH:i:sP').'"')->toContain('"repeat":{')
        ->and(($this->entries)())->toBe([['Připomínky', 'záloha na DPH', 'open']])
        ->and($row->remind_at?->equalTo($when))->toBeTrue()
        ->and($row->recurrence)->toEqual(['unit' => 'monthly', 'every' => 1, 'day' => $when->day, 'time' => '08:00'])
        ->and(($this->changes)())->toBe(['notebook_entry_added'])
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0);
});

it('připomínka s časem, který nejde přečíst nebo už byl, se nezapíše a Bára dostane radu', function (string $remindAt, string $expected) {
    [$text, $error] = ($this->call)(['text' => 'lepidlo', 'remind_at' => $remindAt]);

    expect($error)->toBeTrue()
        ->and($text)->toStartWith($expected)
        ->and(($this->entries)())->toBe([]);
})->with([
    'slovy' => ['v pátek ráno', NotebookTool::BAD_TIME],
    'bez pásma' => ['2030-01-01T08:00:00', NotebookTool::BAD_TIME],
    'v minulosti' => ['2020-01-01T08:00:00+01:00', 'Nic se nezapsalo. Čas připomínky už byl'],
    'za víc než pět let' => ['2099-01-01T08:00:00+01:00', 'Nic se nezapsalo. Čas připomínky je moc daleko'],
]);

it('čas v UTC se zápisem „Z“ nástroj přijme a Bára ho dostane v pásmu firmy', function () {
    $when = now()->addDays(2)->utc()->setTime(6, 0);

    [$text, $error] = ($this->call)(['text' => 'lepidlo', 'remind_at' => $when->format('Y-m-d\TH:i:s\Z')]);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith('Zapsáno.')
        ->and(CompanyContext::run($this->scene->company->id, fn () => NotebookEntry::query()->sole()->remind_at?->equalTo($when)))->toBeTrue();
});

it('tatáž věc s jiným časem: čas se přepíše a Bára dostane, co bylo a co je teď; množství zůstane původní a řekne se to', function () {
    $first = now()->addDays(3)->setTimezone('Europe/Prague')->setTime(7, 0)->toImmutable();
    $second = $first->addDays(2)->setTime(9, 30);
    ($this->call)(['text' => 'lepidlo', 'quantity' => 2, 'unit' => 'piece', 'remind_at' => $first->format(DATE_ATOM)]);

    [$text, $error] = ($this->call)(['text' => 'lepidlo', 'quantity' => 5, 'unit' => 'piece', 'remind_at' => $second->format(DATE_ATOM)]);
    $row = CompanyContext::run($this->scene->company->id, fn () => NotebookEntry::query()->sole());

    expect($error)->toBeFalse()
        ->and($text)->toStartWith('Tahle věc už v seznamu otevřená byla, čas připomínky jsem přepsala na nový.')
        ->toContain('{"repeat":null,"remind_at":"'.$first->format('Y-m-d\TH:i:sP').'"}')
        ->toContain('"remind_at":"'.$second->format('Y-m-d\TH:i:sP').'"')
        ->toContain(NotebookTool::AMOUNT_KEPT)
        ->and($row->remind_at?->equalTo($second))->toBeTrue()
        ->and((float) $row->quantity)->toBe(2.0)
        ->and($text)->not->toContain('zůstal původní');
});

it('vrácení záznamu do open Báře řekne, že je bez připomínky', function () {
    ($this->call)(['text' => 'lepidlo', 'remind_at' => now()->addDays(3)->setTimezone('Europe/Prague')->format(DATE_ATOM)]);
    $id = ($this->first)();
    BlindFake::knows($id, 'záznam z přípravy testu; Bára ho má z výsledku zápisu, test ten krok vynechává');
    ($this->call)(['entry_id' => $id, 'list' => null, 'state' => 'cancelled'], 'Lepidlo zruš.');

    [$reopened] = ($this->call)(['entry_id' => $id, 'list' => null, 'state' => 'open'], 'Lepidlo vrať.');
    [$done] = ($this->call)(['entry_id' => $id, 'list' => null, 'state' => 'done'], 'Lepidlo mám.');

    expect($reopened)->toStartWith('Stav záznamu je změněný.')->toContain(NotebookTool::REOPENED_WITHOUT_REMINDER)->not->toContain('"remind_at"')
        ->and($done)->not->toContain(NotebookTool::REOPENED_WITHOUT_REMINDER);
});

it('o kom záznam je, pošle model jako person_id nebo adresu z hledání; Bára lidi u záznamu vidí a při druhém zápisu se doplní', function () {
    $company = $this->scene->company;
    $novak = People::create($company, 'Karel Novák', '+420777000777');
    $soused = People::create($company, 'Petr Soused', '+420777000778');
    foreach ([$novak, $soused] as $id) {
        BlindFake::knows($id, 'člověk z přípravy testu; Bára ho má z hledání, test ten krok vynechává');
    }

    [$text, $error] = ($this->call)(['text' => 'Novák chce na jaře plot', 'person_ids' => ["people/{$novak}", $novak]], 'Zapiš si, že Novák chce na jaře plot.');
    [$again] = ($this->call)(['text' => 'Novák chce na jaře plot', 'person_ids' => [$soused]]);
    [$nobody] = ($this->call)(['text' => 'silikon', 'person_ids' => []]);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith('Zapsáno.')->toContain('"person_ids":["'.$novak.'"]')
        ->and($again)->toStartWith('Tahle věc už v seznamu otevřená je')->toContain($novak)->toContain($soused)->toContain(NotebookTool::PEOPLE_ADDED)
        ->and($nobody)->toStartWith('Zapsáno.')->not->toContain('person_ids')->not->toContain(NotebookTool::PEOPLE_ADDED);
});

it('člověk jiné firmy, vymyšlené ID nebo jméno místo ID: nic se nezapíše a Bára dostane radu', function () {
    $foreign = People::create(Companies::create('Cizí firma'), 'Karel Novák', '+420777000777');
    BlindFake::knows($foreign, 'cizí člověk schválně: test ověřuje, že ho nástroj nenajde');

    foreach ([$foreign, 'Karel Novák', ''] as $id) {
        [$text, $error] = ($this->call)(['text' => 'Novák chce plot', 'person_ids' => [$this->scene->customerId, $id]]);
        expect($error)->toBeTrue()->and($text)->toStartWith(NotebookTool::NO_PERSON);
    }
    expect(($this->entries)())->toBe([]);
});

it('víc lidí, než záznam unese: volání se odmítne dřív, než se pokus uloží, takže výmaz v něm nemá co přehlédnout', function () {
    $people = array_map(fn (int $i): string => People::create($this->scene->company, "Člověk {$i}", '+4207770008'.sprintf('%02d', $i)), range(0, AddNotebookEntry::PEOPLE_LIMIT));
    foreach ($people as $id) {
        BlindFake::knows($id, 'člověk z přípravy testu; Bára ho má z hledání, test ten krok vynechává');
    }

    [$text, $error] = ($this->call)(['text' => 'schůzka všech sousedů', 'person_ids' => $people]);

    expect($error)->toBeTrue()
        ->and($text)->toContain('/person_ids')
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('command_type', AddNotebookEntry::class)->count()))->toBe(0);
});
