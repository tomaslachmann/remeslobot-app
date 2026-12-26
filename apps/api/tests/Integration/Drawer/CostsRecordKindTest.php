<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Cost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\RecordTotal;
use App\Domain\Drawer\Records\TextQuery;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;

/*
 * Druh záznamu `costs` (#1543, story #65 UC-6) přes registr šuplíku, jak ho dostanou `list_records`, `get_total`,
 * `search_records` a `get_record`: výpis s `cost_id`, filtry, součet po měnách bez nejasných částek a hranice
 * firmy; na konci tytéž věci přes tah řemeslníka se slepým fakem, který id bere jen z promptu. Náklady vidí jen
 * vlastník; každý uživatel firmy je zatím vlastník, a tak se tu role nerozlišují. Částky v haléřích (centech).
 * Dnes je středa 2. 12. 2026 10:00 v pásmu firmy.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Kolik jsem v listopadu utratil?“ | součet nákladů měsíce po měnách, záznamy pod tím |
 * | „Které náklady nemají doklad?“ | seznam nedoložených s `cost_id` |
 * | náklad s nejasnou částkou | ve výpisu „k upřesnění“, v součtu ne, věta to řekne |
 * | tah zákazníka | druh není dostupný |
 * | plátce DPH se ptá, kolik utratil | výsledek nese poznámku, že částka je včetně DPH, Bára to řekne |
 * | neplátce | výsledek bez poznámky o DPH, Bára řekne jen částku |
 * | firma změní plátcovství | platí stav firmy v okamžiku dotazu |
 */

uses(CleanDatabase::class);

/*
 * Firma s náklady: v listopadu cesta (2 000 Kč, zakázka, bez dokladu), telefon (500 Kč, režie, bez dokladu),
 * Hornbach (1 234,50 Kč, zakázka, s dokladem), Baumarkt (40 EUR, režie), OBI s nejasnou částkou (režie);
 * v říjnu lepidlo (300 Kč, zakázka, bez dokladu) a účtenka s nejasným datem (100 Kč, zakázka).
 */
beforeEach(function () {
    TimeTravel::to($this, '2026-12-02 10:00');
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->spoken = fn (string $what, string $on, int $total, bool $job = true) => recordCostOf($this->scene, new RecordCost(
        CostOrigin::Spoken, null, $job ? $this->scene->jobId : null, null, $on, $total, 'CZK', null, [], $what,
    ));
    $this->receipt = fn (string $supplier, ?string $on, ?int $total, ?string $currency, bool $job, array $unclear = []) => recordCostOf($this->scene, new RecordCost(
        CostOrigin::ReceiptPhoto, $this->turns->png($supplier), $job ? $this->scene->jobId : null, $supplier, $on, $total, $currency, null, $unclear,
    ));
    $this->trip = ($this->spoken)('cesta k Novákovi', '2026-11-05', 200000);
    $this->phone = ($this->spoken)('telefon', '2026-11-12', 50000, job: false);
    $this->hornbach = ($this->receipt)('Hornbach', '2026-11-20', 123450, 'CZK', true);
    $this->baumarkt = ($this->receipt)('Baumarkt', '2026-11-21', 4000, 'EUR', false);
    $this->obi = ($this->receipt)('OBI', '2026-11-22', null, 'CZK', false, ['total']);
    $this->glue = ($this->spoken)('lepidlo', '2026-10-30', 30000);
    $this->undated = ($this->receipt)('Bauhaus', null, 10000, 'CZK', true, ['purchased_on']);

    $this->owner = Actor::assistantFor($this->scene->company->id, $this->scene->workerId);
    $this->in = fn (Closure $read, ?string $company = null) => CompanyContext::run($company ?? $this->scene->company->id, fn () => $read(app(RecordKinds::class)));
    $this->list = fn (array $filters = [], ?Actor $as = null): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->list($kinds->query('costs', $filters), $as ?? $this->owner));
    $this->search = fn (string $text, ?Actor $as = null): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery($text), $kinds->query('costs'), $as ?? $this->owner));
    $this->read = fn (string $id, ?Actor $as = null): ?array => ($this->in)(fn (RecordKinds $kinds) => $kinds->read("costs/{$id}", $as ?? $this->owner));
    $this->total = fn (array $filters = [], ?Actor $as = null): RecordTotal => ($this->in)(fn (RecordKinds $kinds) => $kinds->total('costs', 'spent', $filters, $as ?? $this->owner));
    $this->ids = fn (RecordPage $page): array => array_map(fn (RecordRow $row) => $row->address->id, $page->items);
});

afterEach(fn () => Turns::repairInserts());

/** Zapíše náklad akcí za řemeslníka scény a vrátí jeho `cost_id`. */
function recordCostOf(Appointments $scene, RecordCost $cost): string
{
    $result = CompanyActions::run($scene->company, $cost, actor: $scene->tradesman());

    return CompanyActions::string($result->data['cost_id'] ?? null, 'Náklad se nezapsal: '.$result->reason);
}

it('„Kolik jsem v listopadu utratil?“: součet listopadu v CZK, cizí měna, nejasná částka i nejasné datum mimo součet a výsledek to řekne', function () {
    $november = ($this->total)(['from' => '2026-11-01', 'to' => '2026-11-30']);

    expect($november)->toMatchObject(['value' => 373450, 'currency' => 'CZK', 'count' => 3])
        ->and($november->phrase())->toBe('3 734,50 Kč')
        ->and($november->notes)->toHaveCount(3)
        ->and($november->notes[0])->toContain('EUR')->toContain('počet: 1')->toContain('currency EUR')
        ->and($november->notes[1])->toContain('nejasnou částkou')->toContain('počet: 1')
        ->and($november->notes[2])->toContain('bez jistého data')->toContain('počet: 1')
        ->and($november->toArray()['notes'])->toBe($november->notes)
        // Pod součtem jsou záznamy, ze kterých vznikl: výpis týchž filtrů.
        ->and(($this->ids)(($this->list)(['from' => '2026-11-01', 'to' => '2026-11-30'])))->toBe([$this->obi, $this->baumarkt, $this->hornbach, $this->phone, $this->trip]);
});

it('cizí měny se do CZK nesčítají: každá má svůj součet a o druhé ví z poznámky', function () {
    $czk = ($this->total)();
    $eur = ($this->total)(['currency' => 'EUR']);

    expect($czk)->toMatchObject(['value' => 413450, 'currency' => 'CZK', 'count' => 5])
        ->and($eur)->toMatchObject(['value' => 4000, 'currency' => 'EUR', 'count' => 1])
        ->and($eur->phrase())->toContain('EUR')
        ->and($eur->notes)->toHaveCount(1)
        ->and($eur->notes[0])->toContain('CZK')->toContain('počet: 6') // i OBI s nejasnou částkou
        // Součet podle total_id je týž dotaz, i s měnou.
        ->and(($this->in)(fn (RecordKinds $kinds) => $kinds->totalById($eur->id(), $this->owner)))->toMatchObject(['value' => 4000, 'currency' => 'EUR']);
});

it('„Které náklady nemají doklad?“: seznam nedoložených s cost_id, od nejnovějšího nákupu', function () {
    $page = ($this->list)(['cost_state' => 'missing_receipt']);

    expect(($this->ids)($page))->toBe([$this->phone, $this->trip, $this->glue])
        ->and(array_map(fn (RecordRow $row) => $row->forModel()['cost']['cost_id'] ?? null, $page->items))->toBe([$this->phone, $this->trip, $this->glue])
        ->and($page->items[1]->forModel())->toMatchArray([
            'address' => "costs/{$this->trip}",
            'kind' => 'costs',
            'title' => 'cesta k Novákovi',
            'subtitle' => $this->turns->jobTitle().', 2 000 Kč, bez dokladu',
            'date' => '2026-11-05T00:00:00+01:00',
            'status' => 'missing_receipt',
            // Částku model čte jen v podtitulu k vyslovení (#2080); haléře nese řádek jen aplikaci.
            'cost' => ['cost_id' => $this->trip, 'currency' => 'CZK', 'receipt' => false, 'unclear' => [], 'job' => "jobs/{$this->scene->jobId}"],
        ])
        ->and($page->items[1]->toArray()['cost']['total'] ?? null)->toBe(200000);
});

it('po „doklad nemám“ nese výpis i detail `no_receipt`, stav zůstává bez dokladu; po odvolání ani po doložení ho nenese (#1550)', function () {
    $say = fn (int $version, bool $none) => expect(CompanyActions::run($this->scene->company, new CorrectCost($this->trip, $version, noReceipt: $none), actor: $this->scene->tradesman())->ok())->toBeTrue();
    // Kdo ze seznamu nedoložených značku nese, a jestli ji nese detail téhož nákladu.
    $marked = fn (): array => array_values(array_map(fn (RecordRow $row) => $row->address->id, array_filter(($this->list)(['cost_state' => 'missing_receipt'])->items, fn (RecordRow $row) => ($row->forModel()['cost']['no_receipt'] ?? null) === true)));

    expect($marked())->toBe([])->and(($this->read)($this->trip))->not->toHaveKey('no_receipt');

    $say(1, true);

    expect($marked())->toBe([$this->trip])
        ->and(($this->read)($this->trip))->toMatchArray(['receipt' => false, 'no_receipt' => true, 'cost_state' => 'missing_receipt'])
        ->and(($this->read)($this->phone))->not->toHaveKey('no_receipt');

    $say(2, false);

    expect($marked())->toBe([])->and(($this->read)($this->trip))->not->toHaveKey('no_receipt');

    // Doklad se nakonec našel: značka z dřívějška už neplatí.
    $say(3, true);
    $attached = CompanyActions::run($this->scene->company, new AttachCostReceipt($this->trip, $this->turns->png('doklad'), 200000, 'CZK'), actor: $this->scene->tradesman());
    $row = array_values(array_filter(($this->list)(['cost_state' => 'complete'])->items, fn (RecordRow $row) => $row->address->id === $this->trip))[0];

    expect($attached->ok())->toBeTrue()
        ->and($row->forModel()['cost'] ?? [])->toMatchArray(['receipt' => true])->not->toHaveKey('no_receipt')
        // Soubor účtenky je jen pro aplikaci (#1548).
        ->not->toHaveKey('receipt_file_id')
        ->and(($this->read)($this->trip))->toMatchArray(['receipt' => true])->not->toHaveKey('no_receipt');
});

it('náklad s nejasnou částkou je ve výpisu k upřesnění a v součtu není', function () {
    $page = ($this->list)(['cost_state' => 'needs_clarification']);
    $obi = $page->items[1]->toArray();

    expect(($this->ids)($page))->toBe([$this->undated, $this->obi])
        ->and($obi)->toMatchArray(['title' => 'OBI', 'subtitle' => 'režie, částka k upřesnění', 'status' => 'needs_clarification'])
        ->and($obi['cost'] ?? [])->toMatchArray(['total' => null, 'receipt' => true, 'unclear' => ['total'], 'job' => null])
        ->and(($this->total)(['cost_state' => 'needs_clarification']))->toMatchObject(['value' => 10000, 'count' => 1])
        ->and(($this->total)(['cost_state' => 'needs_clarification'])->notes[0] ?? '')->toContain('nejasnou částkou');
});

it('filtruje zakázku, režii, stav s dokladem a měnu a hledá v popisu, dodavateli a názvu zakázky', function () {
    expect(($this->ids)(($this->list)(['job_id' => $this->scene->jobId])))->toBe([$this->undated, $this->hornbach, $this->trip, $this->glue])
        ->and(($this->ids)(($this->list)(['allocation' => 'overhead'])))->toBe([$this->obi, $this->baumarkt, $this->phone])
        ->and(($this->ids)(($this->list)(['allocation' => 'job', 'from' => '2026-11-01'])))->toBe([$this->hornbach, $this->trip])
        ->and(($this->ids)(($this->list)(['cost_state' => 'complete'])))->toBe([$this->baumarkt, $this->hornbach])
        ->and(($this->ids)(($this->list)(['currency' => 'EUR'])))->toBe([$this->baumarkt])
        ->and(($this->total)(['job_id' => $this->scene->jobId, 'to' => '2026-11-30']))->toMatchObject(['value' => 353450, 'count' => 3])
        ->and(($this->ids)(($this->search)('hornbach')))->toBe([$this->hornbach])
        ->and(($this->ids)(($this->search)('telefon')))->toBe([$this->phone])
        ->and(($this->search)($this->turns->jobTitle())->count)->toBe(4)
        ->and(($this->search)('xyzzy')->count)->toBe(0)
        ->and(fn () => ($this->list)(['currency' => 'koruny']))->toThrow(Rejection::class, 'takhle filtrovat nejde');
});

it('přečtený náklad nese cost_id, peníze, doklad, nejasné údaje, adresu zakázky a položky účtenky (#1465)', function () {
    expect(($this->read)($this->hornbach))->toBe([
        'address' => "costs/{$this->hornbach}",
        'cost_id' => $this->hornbach,
        'description' => null,
        'supplier' => 'Hornbach',
        'purchased_on' => '2026-11-20',
        'total' => '1 234,50 Kč',
        'currency' => 'CZK',
        'vat_amount' => null,
        'origin' => 'receipt_photo',
        'receipt' => true,
        'cost_state' => 'complete',
        'unclear' => [],
        'job' => "jobs/{$this->scene->jobId}",
        'receipt_items' => [],
        'rebilled' => null,
        // Položky zatím nikdo nečetl: čím je přečte `read_receipt` (review #2180 L4).
        'file_id' => ($this->in)(fn () => Cost::query()->findOrFail($this->hornbach)->file_id),
    ])->and(($this->read)($this->phone))->toHaveKey('job', null)
        ->and(($this->read)($this->phone))->not->toHaveKey('file_id');
});

it('přečtený náklad s nečitelnou měnou řekne částku jen číslem, ne jako koruny; cizí měna kódem', function () {
    $unknown = ($this->receipt)('Lidl', '2026-11-15', 123450, null, false, ['currency']);

    expect(($this->read)($unknown))->toMatchArray(['total' => '1 234,50', 'currency' => null, 'unclear' => ['currency']])
        ->and(($this->read)($this->baumarkt))->toMatchArray(['total' => '40 EUR', 'currency' => 'EUR']);
});

it('hranice firmy: náklady cizí firmy nejde přečíst, sečíst ani najít', function () {
    $other = Appointments::scene(phone: '602999888');
    $foreign = recordCostOf($other, new RecordCost(CostOrigin::Spoken, null, $other->jobId, null, '2026-11-10', 999900, 'CZK', null, [], 'cesta k Novákovi'));
    $foreignOwner = Actor::assistantFor($other->company->id, $other->workerId);

    expect(($this->read)($foreign))->toBeNull()
        ->and(($this->ids)(($this->list)()))->not->toContain($foreign)
        ->and(($this->list)(['job_id' => $other->jobId])->count)->toBe(0)
        ->and(($this->ids)(($this->search)('cesta')))->toBe([$this->trip])
        ->and(($this->total)())->toMatchObject(['value' => 413450, 'count' => 5])
        ->and(($this->total)(['job_id' => $other->jobId]))->toMatchObject(['value' => 0, 'count' => 0])
        // Cizí firma svůj náklad vidí, náklady první firmy ne.
        ->and(($this->in)(fn (RecordKinds $kinds) => $kinds->read("costs/{$foreign}", $foreignOwner), $other->company->id))->not->toBeNull()
        ->and(($this->in)(fn (RecordKinds $kinds) => $kinds->read("costs/{$this->trip}", $foreignOwner), $other->company->id))->toBeNull()
        ->and(($this->in)(fn (RecordKinds $kinds) => $kinds->total('costs', 'spent', [], $foreignOwner), $other->company->id))->toMatchObject(['value' => 999900, 'count' => 1]);
});

it('okraje součtu: konec období včetně, cizí měna jen s nejasnou částkou, nejasná měna zvlášť a jinde poznámky nejsou', function () {
    $lastDay = ($this->spoken)('nářadí', '2026-11-30', 1000, job: false);
    ($this->spoken)('parkování', '2026-12-01', 2000, job: false);
    $unknown = ($this->receipt)('Lidl', '2026-11-15', 5000, null, false, ['currency']);
    ($this->receipt)('Biedronka', '2026-11-16', null, 'PLN', false, ['total']);
    $november = ($this->total)(['from' => '2026-11-01', 'to' => '2026-11-30']);
    $eur = ($this->total)(['currency' => 'EUR']);

    expect($november)->toMatchObject(['value' => 374450, 'currency' => 'CZK', 'count' => 4])
        ->and(($this->ids)(($this->list)(['from' => '2026-11-30', 'to' => '2026-11-30'])))->toBe([$lastDay])
        ->and($november->notes)->toHaveCount(5)
        ->and($november->notes[0])->toContain('EUR')->toContain('počet: 1')
        // Měna jen s nejasnou částkou se v poznámce objeví taky.
        ->and($november->notes[1])->toContain('PLN')->toContain('počet: 1')->toContain('currency PLN')
        ->and($november->notes[2])->toContain('nejasnou částkou')->toContain('počet: 1')
        ->and($november->notes[3])->toContain('nejasnou měnou')->toContain('počet: 1')
        ->and($november->notes[4])->toContain('bez jistého data')
        // Výpis s filtrem měny náklad s nejasnou měnou nevrátí a poznámka to říká stejně.
        ->and(($this->ids)(($this->list)(['currency' => 'EUR'])))->toBe([$this->baumarkt])
        ->and(($this->ids)(($this->list)(['cost_state' => 'needs_clarification'])))->toContain($unknown)
        ->and(implode(' ', $eur->notes))->not->toContain('nejasnou částkou')->toContain('nejasnou měnou')
        // Druh bez poznámek (faktury) je ve výsledku get_total nemá.
        ->and(array_keys(($this->in)(fn (RecordKinds $kinds) => $kinds->total('invoices', 'amount_due', [], $this->owner))->toArray()))->toBe(['total_id', 'phrase', 'currency', 'count']);
});

it('Hlídač bez uživatele náklady nečte ani nesčítá: odmítnutí s důvodem, ne prázdná stránka', function () {
    $watcher = Actor::assistant($this->scene->company->id);

    expect(fn () => ($this->list)([], $watcher))->toThrow(Rejection::class, 'Záznamy druhu costs vidí jen vlastník firmy')
        ->and(fn () => ($this->search)('cesta', $watcher))->toThrow(Rejection::class, 'Záznamy druhu costs vidí jen vlastník firmy')
        ->and(fn () => ($this->read)($this->trip, $watcher))->toThrow(Rejection::class, 'Záznamy druhu costs vidí jen vlastník firmy')
        ->and(fn () => ($this->total)([], $watcher))->toThrow(Rejection::class, 'Finance vidí jen vlastník');
});

it('tah: „Kolik jsem v listopadu utratil?“ sečte get_total a Bára řekne částku od kódu; poznámky jí řeknou, co v součtu není', function () {
    $model = TradesmanTurns::ask($this->scene, 'Kolik jsem v listopadu utratil?', [
        Reply::withToolCall(GetTotalTool::NAME, ['kind' => 'costs', 'measure' => 'spent', 'filters' => ['from' => '2026-11-01', 'to' => '2026-11-30']], id: 'call_total'),
        Reply::withText('V listopadu jsi utratil 3 734,50 Kč, bez nákladů v jiné měně a bez nejasné částky.'),
        ReplyTurns::checkPasses(),
    ]);
    [[$text, $error]] = ReplyTurns::results($model);
    $body = json_decode($text, true, 8, JSON_THROW_ON_ERROR)['body'];

    expect($error)->toBeFalse()
        ->and($body)->toMatchArray(['currency' => 'CZK', 'count' => 3, 'phrase' => '3 734,50 Kč'])
        ->and($body)->not->toHaveKey('value')
        ->and($body['notes'])->toHaveCount(3)
        ->and(array_column(array_filter(TradesmanTurns::entries($this->scene), fn (array $entry) => $entry[0] === 'text_assistant'), 1))
        ->toBe([['text' => 'V listopadu jsi utratil 3 734,50 Kč, bez nákladů v jiné měně a bez nejasné částky.']]);
});

it('tah: „Které náklady nemají doklad?“ vypíše nedoložené s cost_id a v další zprávě na náklad naváže z paměti nástrojů', function () {
    $first = ToolMemories::say($this->scene, 'Které náklady nemají doklad?', Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'costs', 'filters' => ['cost_state' => 'missing_receipt']]));
    $listed = json_decode(ReplyTurns::results($first)[0][0], true, 16, JSON_THROW_ON_ERROR)['body'];
    TimeTravel::to($this, '2026-12-02 10:04');

    // Odvozený fake: `cost_id` telefonu vezme z výpisu v bloku paměti, jinak volání nemá co poslat.
    $second = ToolMemories::say($this->scene, 'A ten telefon, kdy to bylo?', function (Prompt $prompt): Reply {
        $rows = json_decode(ToolMemories::remembered($prompt, ListRecordsTool::NAME)['result'], true, 16, JSON_THROW_ON_ERROR)['body']['items'] ?? [];
        $phone = array_values(array_filter($rows, fn (array $row) => $row['title'] === 'telefon'))[0]['cost']['cost_id'] ?? 'chybi';

        return Reply::withToolCall(GetRecordTool::NAME, ['address' => "costs/{$phone}"]);
    });
    [[$text, $error]] = ReplyTurns::results($second);

    expect(array_map(fn (array $row) => [$row['cost']['cost_id'], $row['status']], $listed['items']))->toBe([
        [$this->phone, 'missing_receipt'], [$this->trip, 'missing_receipt'], [$this->glue, 'missing_receipt'],
    ])
        ->and($error)->toBeFalse()
        ->and(json_decode($text, true, 16, JSON_THROW_ON_ERROR)['body']['record'] ?? [])->toMatchArray(['cost_id' => $this->phone, 'purchased_on' => '2026-11-12', 'job' => null]);
});

it('tah zákazníka: náklady nejsou dostupné, žádný jeho nástroj druh costs nečte ani nesčítá', function () {
    $tools = app(TurnTools::class)->forMode(AssistantMode::Customer);
    $reading = array_filter($tools, fn (TurnTool $tool) => str_contains($tool->definition()->parametersSchema, '"costs"') || str_contains($tool->definition()->description, 'costs'));

    expect(array_intersect(array_map(fn (TurnTool $tool) => $tool->name(), $tools), [ListRecordsTool::NAME, GetTotalTool::NAME, GetRecordTool::NAME]))->toBe([])
        ->and($reading)->toBe([])
        // Řemeslník druh dostane.
        ->and(app(TurnTools::class)->get(ListRecordsTool::NAME)->definition()->parametersSchema)->toContain('"costs"')
        ->and(app(TurnTools::class)->get(GetTotalTool::NAME)->definition()->description)->toContain('costs: spent');
});

it('plátce DPH: součet útraty nese poznámku, že částka je včetně DPH; neplátce ji nemá; platí stav firmy v okamžiku dotazu', function () {
    $november = ['from' => '2026-11-01', 'to' => '2026-11-30'];
    $vatNotes = fn (RecordTotal $total) => array_values(array_filter($total->notes, fn (string $note) => str_contains($note, 'DPH')));

    // Neplátce (výchozí firma scény): jen poznámky o tom, co v součtu chybí, o DPH nic.
    $before = ($this->total)($november);
    PriceList::vatPayer($this->scene->company, true);
    $payer = ($this->total)($november);
    $payerEur = ($this->total)(['currency' => 'EUR']);
    PriceList::vatPayer($this->scene->company, false);
    $after = ($this->total)($november);

    expect($vatNotes($before))->toBe([])
        ->and($before->notes)->toHaveCount(3)
        // Plátce: tytéž hodnoty a poznámky jako dřív, navíc poslední věta o DPH.
        ->and($payer->value)->toBe($before->value)
        ->and($payer->notes)->toHaveCount(4)
        ->and(array_slice($payer->notes, 0, 3))->toBe($before->notes)
        ->and($payer->notes[3])->toContain('plátce DPH')->toContain('včetně DPH')
        ->and($vatNotes($payerEur))->toHaveCount(1)
        // Firma přestala být plátcem: poznámka zmizela.
        ->and($vatNotes($after))->toBe([])
        ->and($after->notes)->toBe($before->notes);
});

it('plátce DPH: i nulový součet, a jiné druhy záznamů o DPH nic nedoplňují', function () {
    PriceList::vatPayer($this->scene->company, true);
    $empty = ($this->total)(['from' => '2025-01-01', 'to' => '2025-01-31']);
    $invoices = ($this->in)(fn (RecordKinds $kinds) => $kinds->total('invoices', 'amount_due', [], $this->owner));

    expect($empty->value)->toBe(0)
        // Náklad bez data do období nespadl (poznámka), věta o DPH je až za ním.
        ->and($empty->notes)->toHaveCount(2)
        ->and($empty->notes[1])->toContain('včetně DPH')
        ->and(array_keys($invoices->toArray()))->toBe(['total_id', 'phrase', 'currency', 'count']);
});

/** Odvozený fake: větu o součtu poskládá z výsledku nástroje, jak ho dostal v promptu, ne z textu testu. */
function spentAnswer(Prompt $prompt): Reply
{
    $result = null;
    foreach ($prompt->messages as $message) {
        foreach ($message->content as $block) {
            if ($block instanceof ToolResult) {
                $result = json_decode($block->content, true, 8, JSON_THROW_ON_ERROR)['body'];
            }
        }
    }
    expect($result)->toBeArray('Prompt nemá výsledek součtu.');
    $vat = array_filter($result['notes'] ?? [], fn (string $note) => str_contains($note, 'včetně DPH')) !== [];

    return Reply::withText("Utratil jsi {$result['phrase']}".($vat ? ', včetně DPH.' : '.'));
}

it('tah: plátce se ptá, kolik utratil, Bára řekne částku včetně DPH; neplátce jen částku', function (bool $payer, string $said) {
    PriceList::vatPayer($this->scene->company, $payer);
    $model = TradesmanTurns::ask($this->scene, 'Kolik jsem utratil v listopadu?', [
        Reply::withToolCall(GetTotalTool::NAME, ['kind' => 'costs', 'measure' => 'spent', 'filters' => ['from' => '2026-11-01', 'to' => '2026-11-30']], id: 'call_total'),
        spentAnswer(...),
        ReplyTurns::checkPasses(),
    ]);
    [[$text, $error]] = ReplyTurns::results($model);
    $notes = json_decode($text, true, 8, JSON_THROW_ON_ERROR)['body']['notes'];

    expect($error)->toBeFalse()
        ->and($notes)->toHaveCount($payer ? 4 : 3)
        ->and(array_column(array_filter(TradesmanTurns::entries($this->scene), fn (array $entry) => $entry[0] === 'text_assistant'), 1))
        ->toBe([['text' => $said]]);
})->with([
    'plátce' => [true, 'Utratil jsi 3 734,50 Kč, včetně DPH.'],
    'neplátce' => [false, 'Utratil jsi 3 734,50 Kč.'],
]);
