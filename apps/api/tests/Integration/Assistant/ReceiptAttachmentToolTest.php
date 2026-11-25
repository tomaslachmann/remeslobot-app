<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Assistant\Tools\ReadReceipt\ReadReceiptTool;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\Receipts\ReceiptReader;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Fotka k nákladu z věty (#1461) přes šev tahu s fake modelem. Nástroj je znovuvstupní: Bára si mezi tahy
 * `cost_id` nepamatuje (#1492), takže každé volání s `file_id` vrátí stav fotky a platné další kroky. Hlídá se
 * tu, co smí kód udělat sám (doložit při shodě částky, zapsat samostatnou účtenku), co jen na pokyn (přepsat
 * částku, odpojit) a že nikdy nevznikne dvojí náklad. Jestli po těch krocích sáhne skutečný model, ověřil živý běh.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->photo = fn (string $name): string => $this->turns->photo(FileFixtures::png($name));
    $this->result = fn (FakeModel $model, int $call = 0): string => ReplyTurns::results($model)[$call][0];
    $this->paid = fn (FakeModel $model): bool => in_array(ReceiptReader::PURPOSE, array_column($model->prompts(), 'purpose'), true);
    $this->events = fn (string $name): array => CompanyActions::events($this->scene->company, "cost.receipt_{$name}");
    $this->call = fn (string $file, array $input = []): Reply => Reply::withToolCall(ReadReceiptTool::NAME, ['file_id' => $file, ...$input]);
});

afterEach(fn () => Turns::repairInserts());

it('volnou fotku se stejnou částkou doloží k jedinému nákladu z věty sám a opakování nic nezdvojí', function () {
    $cost = $this->turns->spoken();
    $file = ($this->photo)('shodna');

    // Nepovinné údaje posílá model i jako null nebo text „null“: je to vynechaný údaj, ne chybné ID.
    $first = $this->turns->read($file, $this->turns->receipt(), ['cost_id' => 'null', 'job_id' => '', 'mode' => null], 'Tady je doklad k té cestě.');
    $again = $this->turns->read($file, said: 'Máš ten doklad?');

    expect($this->turns->costs())->toBe([['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'spoken']])
        ->and(($this->result)($first))->toStartWith('Fotka je teď doklad u nákladu z věty (cost_id '.$cost.')')
        ->and(($this->result)($first))->toContain('{"description":"cesta k Novákovi","purchased_on"')->not->toContain('na účtence je', 'supplier')
        ->and(($this->result)($again))->toStartWith('Tahle fotka už je doklad u nákladu z věty (cost_id '.$cost.')')->toContain('mode detach')
        ->and(($this->paid)($again))->toBeFalse()
        ->and(($this->events)('attached'))->toEqual([[
            'type' => 'cost.receipt_attached',
            'aggregate_id' => $cost,
            'payload' => [
                'file_id' => $file, 'previous_total' => 123450, 'previous_currency' => 'czk',
                'receipt_total' => 123450, 'receipt_currency' => 'czk', 'total' => 123450, 'currency' => 'czk',
            ],
        ]]);
});

it('při jiné částce nebo měně nic nepřipojí ani nezapíše a vrátí náklad s cost_id a tím, co je na účtence', function (int $total, string $currency, string $job, string $shown) {
    config(['cache.default' => 'database']); // Čtení fotky a viděné náklady přežijí do dalšího tahu i v databázovém store.
    $cost = $this->turns->spoken();
    $file = ($this->photo)('jina-castka');

    $offer = $this->turns->read($file, $this->turns->receipt([
        'total' => $total, 'currency' => $currency, 'job' => $job, 'job_id' => $job === 'job' ? $this->scene->jobId : null,
    ]), said: 'Tady je účtenka.');

    expect($this->turns->costs())->toBe([['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'spoken']])
        ->and(($this->result)($offer))->toStartWith('Nic se nezapsalo ani nepřipojilo.')
        ->and(($this->result)($offer))->toContain($cost, 'cesta k Novákovi', '"total":"1 234,50 Kč"', '"supplier":"Hornbach Brno"', '"total":"'.$shown.'"', 'mode new')
        ->and(($this->events)('attached'))->toBe([]);

    // V dalším tahu Bára cost_id nezná: stejné volání ho vrátí znovu, fotka se podruhé nečte a řemeslníkovo „ano“ jde provést i bez něj.
    $next = $this->turns->turn('Jo, to je ono.', [($this->call)($file), ($this->call)($file, ['mode' => 'attach'])]);

    expect(($this->result)($next))->toBe(($this->result)($offer))
        ->and(($this->paid)($next))->toBeFalse()
        ->and(($this->result)($next, 1))->toStartWith('Fotka je teď doklad u nákladu z věty (cost_id '.$cost.')')
        ->and(($this->result)($next, 1))->toContain('Zapsaná částka zůstala 1 234,50 Kč, na účtence je '.$shown, 'mode use_receipt_amount')
        ->and($this->turns->costs())->toBe([['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'spoken']]);
})->with([
    'jiná částka u téže zakázky' => [150000, 'CZK', 'job', '1 500 Kč'],
    'stejné číslo v jiné měně' => [123450, 'EUR', 'job', '1 234,50 EUR'],
    'jiná částka a zakázku čtení nepoznalo' => [150000, 'CZK', 'unclear', '1 500 Kč'],
]);

it('částku přepíše jen na samostatný pokyn v další zprávě, částkou z události a se záznamem původní', function () {
    $cost = $this->turns->spoken(200000);
    $file = ($this->photo)('rozdil');

    // Doložení i pokus o přepsání v téže zprávě: přepsání neprojde, řemeslník obě částky ještě neviděl.
    $attached = $this->turns->turn('Přikládám doklad k té cestě.', [
        ($this->call)($file, ['cost_id' => $cost]),
        $this->turns->receipt(['total' => 210000]),
        ($this->call)($file, ['mode' => 'use_receipt_amount']),
    ]);
    expect($this->turns->costs()[0])->toMatchArray(['file_id' => $file, 'total' => 200000])
        ->and(($this->result)($attached))->toContain('Zapsaná částka zůstala 2 000 Kč, na účtence je 2 100 Kč')
        ->and(($this->result)($attached, 1))->toStartWith('Částku jsem nepřepsala')->toContain('Zapsaná částka je 2 000 Kč, na účtence je 2 100 Kč')
        ->and(($this->events)('amount_corrected'))->toBe([]);

    // Po `clarify_cost` s částkou model sahá sám: náklad nezmění a pošle Báru na správný krok přes fotku.
    $clarified = $this->turns->turn('Vezmi to podle účtenky.', [Reply::withToolCall(ClarifyCostTool::NAME, [
        'cost_id' => $cost, 'supplier' => null, 'purchased_on' => null, 'total' => 210000, 'currency' => 'CZK', 'job_id' => null, 'overhead' => false,
    ])]);
    expect(ReplyTurns::results($clarified)[0][1])->toBeTrue()
        ->and(($this->result)($clarified))->toEndWith(ClarifyCostTool::RECEIPT_AMOUNT)
        ->and($this->turns->costs()[0])->toMatchArray(['file_id' => $file, 'total' => 200000]);

    // Pokyn s jinou, volnou fotkou nic nezmění a fotku nečte.
    $free = ($this->photo)('jiny-doklad');
    $wrong = $this->turns->read($free, input: ['mode' => 'use_receipt_amount'], said: 'Vezmi to podle účtenky.');
    expect(($this->result)($wrong))->toStartWith('Tahle fotka zatím není doklad u žádného nákladu z věty')->toContain('mode attach')
        ->and(($this->paid)($wrong))->toBeFalse()
        ->and($this->turns->costs()[0])->toMatchArray(['file_id' => $file, 'total' => 200000]);

    // Další zpráva: Bára cost_id nezná, stačí file_id. Stav fotky jí cestu řekne znovu.
    $state = $this->turns->read($file, said: 'Vezmi to podle účtenky.');
    $saved = $this->turns->read($file, input: ['mode' => 'use_receipt_amount'], said: 'Fakt, podle účtenky.');
    $retry = $this->turns->read($file, input: ['mode' => 'use_receipt_amount'], said: 'Oprav částku podle účtenky.');

    expect(($this->result)($state))->toContain($cost, 'Zapsaná částka je 2 000 Kč, na účtence je 2 100 Kč', 'mode use_receipt_amount')
        ->and(($this->result)($saved))->toStartWith('Částka nákladu (cost_id '.$cost.') je přepsaná podle doložené účtenky: místo 2 000 Kč')->toContain('"total":"2 100 Kč"')
        ->and(($this->result)($retry))->toStartWith('Náklad (cost_id '.$cost.') už částku podle doložené účtenky má')
        ->and(($this->paid)($saved))->toBeFalse()
        ->and($this->turns->costs())->toBe([['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 210000, 'origin' => 'spoken']])
        ->and(($this->events)('amount_corrected'))->toEqual([[
            'type' => 'cost.receipt_amount_corrected', 'aggregate_id' => $cost, 'payload' => [
                'file_id' => $file, 'previous_total' => 200000, 'previous_currency' => 'czk', 'total' => 210000, 'currency' => 'czk',
            ],
        ]]);
});

it('přepsání podle účtenky nepřebije částku, která se od doložení změnila', function () {
    $cost = $this->turns->spoken();
    $file = ($this->photo)('zastarala-oprava');
    $this->turns->read($file, $this->turns->receipt(['total' => 210000]), ['cost_id' => $cost]);
    expect(CompanyActions::run($this->scene->company, new RunStatement('update costs set total = ? where id = ?', [150000, $cost]))->ok())->toBeTrue();

    $stale = $this->turns->read($file, input: ['mode' => 'use_receipt_amount'], said: 'Použij částku z účtenky.');

    expect(($this->result)($stale))->toContain('se od doložení fotky změnila')
        ->and($this->turns->costs()[0])->toMatchArray(['file_id' => $file, 'total' => 150000])
        ->and(($this->events)('amount_corrected'))->toBe([]);
});

it('víc nákladů se stejnou částkou nerozhodne sám a každé volání hledá znovu, bez staré nabídky', function () {
    $first = $this->turns->spoken(123450, 'první cesta');
    $second = $this->turns->spoken(123450, 'druhá cesta');
    $file = ($this->photo)('dve-cesty');

    $offer = $this->turns->read($file, $this->turns->receipt(['job' => 'job', 'job_id' => $this->scene->jobId]), said: 'Doklad k cestě.');
    $newer = $this->turns->spoken(90000, 'novější materiál');
    $refreshed = $this->turns->read($file, said: 'Ke které to patří?');

    expect(array_column($this->turns->costs(), 'file_id'))->toBe([null, null, null])
        ->and(($this->result)($offer))->toContain($first, $second, 'první cesta', 'druhá cesta')->not->toContain($newer)
        ->and(($this->result)($refreshed))->toContain($first, $second, $newer, 'novější materiál')
        ->and(($this->paid)($refreshed))->toBeFalse();

    $picked = $this->turns->read($file, input: ['cost_id' => $second], said: 'K té druhé.');

    expect(($this->result)($picked))->toStartWith('Fotka je teď doklad u nákladu z věty (cost_id '.$second.')')
        ->and(array_column($this->turns->costs(), 'file_id'))->toBe([null, $file, null])
        ->and(($this->events)('attached'))->toHaveCount(1);
});

it('fotka hned po nákladu z rozhovoru nabídne ten náklad i při jiné částce a nejasné zakázce', function () {
    $this->turns->turn('Zapiš 2 000 Kč za cestu.', [Reply::withToolCall(RecordCostTool::NAME, [
        'job_id' => $this->scene->jobId, 'overhead' => false, 'total' => 200000,
        'currency' => 'CZK', 'description' => 'cesta', 'purchased_on' => null,
    ])]);
    $cost = $this->turns->costIds()[0];
    $file = ($this->photo)('pozdeji');

    $offer = $this->turns->read($file, $this->turns->receipt(['job' => 'unclear']), said: 'Tady je fotka.');

    expect($this->turns->costIds())->toBe([$cost])
        ->and($this->turns->costs()[0]['file_id'])->toBeNull()
        ->and(($this->result)($offer))->toStartWith('Nic se nezapsalo ani nepřipojilo.')->toContain($cost);
});

it('potvrzené doložení k jedinému nákladu s jinou částkou nepřipojí naslepo a bez nákladu nic nezapíše', function () {
    $file = ($this->photo)('doklad');

    // Žádný náklad bez dokladu: „doklad k dřívějšímu“ není pokyn k novému zápisu, ten musí přijít zvlášť.
    $none = $this->turns->read($file, $this->turns->receipt(['total' => 150000, 'job' => 'job', 'job_id' => $this->scene->jobId]), ['mode' => 'attach'], 'Doklad k té cestě.');
    expect(($this->result)($none))->toStartWith('Nic se nezapsalo ani nepřipojilo: řemeslník nemá žádný zapsaný náklad bez dokladu')->toContain('"total":"1 500 Kč"', 'mode new')
        ->and($this->turns->costs())->toBe([]);

    // První volání náklad jen ukáže vedle účtenky (popis a obě částky), teprve další ho připojí; zapsaná částka zůstane.
    $cost = $this->turns->spoken(200000, 'cesta');
    $turn = $this->turns->turn('Jo, patří k té cestě.', [($this->call)($file, ['mode' => 'attach']), ($this->call)($file, ['mode' => 'attach'])]);

    expect(($this->result)($turn))->toStartWith('Nic se nezapsalo ani nepřipojilo. Na účtence je')->toContain($cost, '"description":"cesta"', '"total":"2 000 Kč"')
        ->and(($this->result)($turn, 1))->toStartWith('Fotka je teď doklad u nákladu z věty (cost_id '.$cost.')')->toContain('Zapsaná částka zůstala 2 000 Kč, na účtence je 1 500 Kč')
        ->and(($this->paid)($turn))->toBeFalse()
        ->and($this->turns->costs())->toBe([['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 200000, 'origin' => 'spoken']]);

    // Víc nákladů „attach“ nerozhodne: vrátí je a Bára pošle cost_id.
    $this->turns->spoken(50000, 'lepidlo');
    $this->turns->spoken(60000, 'spárovačka');
    $other = ($this->photo)('dalsi-doklad');
    $many = $this->turns->turn('Doklad k tomu materiálu.', [
        ($this->call)($other, ['mode' => 'attach']),
        $this->turns->receipt(['total' => 70000, 'job' => 'job', 'job_id' => $this->scene->jobId]),
        ($this->call)($other, ['mode' => 'attach']),
    ]);

    expect(($this->result)($many, 1))->toBe(($this->result)($many))->toContain('lepidlo', 'spárovačka')
        ->and(array_column($this->turns->costs(), 'file_id'))->toBe([$file, null, null]);
});

it('novou účtenku vedle nedoloženého nákladu zapíše, až když Bára ten náklad viděla', function (int $total) {
    $cost = $this->turns->spoken(200000, 'cesta');
    $file = ($this->photo)('material');

    // Rovnou „nový“: nejdřív uvidí, že by šlo o doklad k cestě (ani shodná částka ji k ní nepřipojí). Druhé volání téhož tahu už zapíše.
    $turn = $this->turns->turn('Účtenka za materiál, zapiš ji.', [
        ($this->call)($file, ['mode' => 'new']),
        $this->turns->receipt(['total' => $total, 'job' => 'job', 'job_id' => $this->scene->jobId]),
        ($this->call)($file, ['mode' => 'new']),
    ]);

    expect(($this->result)($turn))->toStartWith('Nic se nezapsalo ani nepřipojilo.')->toContain($cost)
        ->and(($this->result)($turn, 1))->toStartWith('Účtenka je zapsaná jako náklad firmy')
        ->and($this->turns->costs())->toBe([
            ['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 200000, 'origin' => 'spoken'],
            ['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => $total, 'origin' => 'receipt_photo'],
        ])
        ->and(($this->events)('attached'))->toBe([]);

    // Náklad, který přibyl až po nabídce, Bára neviděla: další fotka s „nový“ ho nejdřív ukáže.
    $other = ($this->photo)('dalsi-material');
    $this->turns->read($other, $this->turns->receipt(['total' => 70000, 'job' => 'job', 'job_id' => $this->scene->jobId]), said: 'A tahle?');
    $later = $this->turns->spoken(50000, 'lepidlo');
    $shown = $this->turns->read($other, input: ['mode' => 'new'], said: 'To je nový nákup.');

    expect(($this->result)($shown))->toStartWith('Nic se nezapsalo ani nepřipojilo.')->toContain($later)
        ->and($this->turns->costs())->toHaveCount(3);
})->with(['jiná částka' => [150000], 'stejná částka jako náklad' => [200000]]);

it('samostatnou účtenku bez souvisejícího nedoloženého nákladu zapíše hned cestou #504', function () {
    $other = Jobs::create($this->scene->company, People::create($this->scene->company, 'Nová zákaznice', '+420602555998'), 'Jiná zakázka');
    CompanyActions::run($this->scene->company, new RecordCost(CostOrigin::Spoken, null, $other, null, null, 80000, 'CZK', null, [], 'materiál jinam'), actor: $this->scene->tradesman());
    $file = ($this->photo)('samostatna');

    $model = $this->turns->read($file, $this->turns->receipt(['job' => 'job', 'job_id' => $this->scene->jobId]));

    expect(($this->result)($model))->toStartWith('Účtenka je zapsaná jako náklad firmy')
        ->and(array_column($this->turns->costs(), 'origin'))->toBe(['spoken', 'receipt_photo'])
        ->and($this->turns->costs()[1])->toMatchArray(['file_id' => $file, 'job_id' => $this->scene->jobId]);
});

it('účtenka přečtená jako režie se nezapíše vedle nedoloženého režijního nákladu z věty s jinou částkou', function () {
    $cost = $this->turns->spoken(80000, 'benzín', job: false);
    $file = ($this->photo)('rezie');

    $offer = $this->turns->read($file, $this->turns->receipt(['total' => 90000]), said: 'Účtenka z pumpy.');

    expect(($this->result)($offer))->toStartWith('Nic se nezapsalo ani nepřipojilo.')->toContain($cost, 'benzín', 'režie')
        ->and($this->turns->costs())->toBe([['file_id' => null, 'job_id' => null, 'total' => 80000, 'origin' => 'spoken']]);
});

it('chybně doloženou fotku odpojí, náklad zůstane a fotka se k němu sama nevrátí', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $file = ($this->photo)('omyl');
    $this->turns->read($file, $this->turns->receipt(['total' => 200000, 'job' => 'job', 'job_id' => $this->scene->jobId]), said: 'Účtenka za materiál.');
    expect($this->turns->costs()[0])->toMatchArray(['file_id' => $file, 'total' => 200000]);

    // Přesun jinam ani nový zápis bez odpojení nejde: výsledek řekne, u čeho fotka je a jak ji odpojit.
    $glue = $this->turns->spoken(50000, 'lepidlo');
    $elsewhere = $this->turns->read($file, input: ['cost_id' => $glue], said: 'Patří k lepidlu.');
    $mistargeted = $this->turns->read($file, input: ['cost_id' => $glue, 'mode' => 'detach'], said: 'Odpoj ji od lepidla.');
    $new = $this->turns->read($file, input: ['mode' => 'new'], said: 'Je to nový nákup.');
    expect(ReplyTurns::results($elsewhere)[0][1])->toBeTrue()
        ->and(($this->result)($elsewhere))->toStartWith('Nic se nezměnilo a nic nového se nezapsalo: tahle fotka je teď doklad u nákladu z věty (cost_id '.$cost.')')->toContain('mode detach')
        ->and(($this->result)($mistargeted))->toBe(($this->result)($elsewhere))
        ->and(($this->result)($new))->toBe(($this->result)($elsewhere))
        ->and($this->turns->costs()[0]['file_id'])->toBe($file)
        ->and($this->turns->costs())->toHaveCount(2);

    $detached = $this->turns->turn('Ne, ta účtenka k cestě nepatří, je to materiál.', [($this->call)($file, ['mode' => 'detach']), ($this->call)($file, ['mode' => 'detach'])]);
    expect(($this->result)($detached))->toStartWith('Fotka je odpojená od nákladu (cost_id '.$cost.')')->toContain('mode new')->not->toContain('před opravou')
        ->and(($this->result)($detached, 1))->toStartWith('Tahle fotka zatím není doklad u žádného nákladu z věty')
        ->and($this->turns->costs()[0])->toBe(['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 200000, 'origin' => 'spoken'])
        ->and(($this->events)('detached'))->toEqual([[
            'type' => 'cost.receipt_detached', 'aggregate_id' => $cost, 'payload' => [
                'file_id' => $file, 'previous_total' => 200000, 'previous_currency' => 'czk', 'total' => 200000, 'currency' => 'czk',
            ],
        ]]);

    // Stejná částka by fotku dřív připojila zpátky. Odpojený náklad zůstává mezi nedoloženými, jen označený: sám se nepřipojí.
    $after = $this->turns->read($file, said: 'Tak ji zapiš.');
    $recorded = $this->turns->read($file, input: ['mode' => 'new'], said: 'Jako nový nákup.');

    expect(($this->result)($after))->toStartWith('Nic se nezapsalo ani nepřipojilo.')->toContain('lepidlo', $cost, 'nechal odpojit')
        ->and(substr_count(($this->result)($after), 'nechal odpojit'))->toBe(1)
        ->and(($this->paid)($after))->toBeFalse()
        ->and(($this->result)($recorded))->toStartWith('Účtenka je zapsaná jako náklad firmy')
        ->and($this->turns->costs())->toBe([
            ['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 200000, 'origin' => 'spoken'],
            ['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 50000, 'origin' => 'spoken'],
            ['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 200000, 'origin' => 'receipt_photo'],
        ])
        ->and(($this->events)('attached'))->toHaveCount(1);
});

it('odpojenou fotku vrátí k témuž nákladu jen na pokyn řemeslníka a novou účtenku po odpojení zapíše hned', function (int $receipt) {
    $cost = $this->turns->spoken(200000, 'cesta');
    $file = ($this->photo)('tam-a-zpet-pokynem');
    $this->turns->read($file, $this->turns->receipt(['total' => $receipt, 'job' => 'job', 'job_id' => $this->scene->jobId]), ['cost_id' => $cost], 'Doklad k cestě.');
    $this->turns->read($file, input: ['mode' => 'detach'], said: 'Ne, ta účtenka k cestě nepatří.');

    // Bez pokynu se k odpojenému nákladu nevrátí ani při shodné částce; `cost_id` Bára z minula nezná, stačí `mode attach`.
    $unprompted = $this->turns->read($file, said: 'Co s tou účtenkou je?');
    $back = $this->turns->read($file, input: ['mode' => 'attach'], said: 'Promiň, spletl jsem se, ta účtenka k té cestě patří.');

    expect(($this->result)($unprompted))->toStartWith('Nic se nezapsalo ani nepřipojilo. Na účtence je')->toContain($cost, 'nechal odpojit')
        ->and(($this->result)($back))->toStartWith('Fotka je teď doklad u nákladu z věty (cost_id '.$cost.')')
        ->and($this->turns->costs())->toBe([['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 200000, 'origin' => 'spoken']])
        ->and(($this->events)('attached'))->toHaveCount(2);

    // Když je to opravdu jiný nákup: odpojení a nový zápis v jednom tahu, bez mezikroku s nabídkou.
    $moved = $this->turns->turn('Ne, fakt k cestě nepatří, je to materiál.', [($this->call)($file, ['mode' => 'detach']), ($this->call)($file, ['mode' => 'new'])]);

    expect(($this->result)($moved))->toStartWith('Fotka je odpojená od nákladu (cost_id '.$cost.')')->toContain('mode new', 'co jsi udělala')
        ->and(($this->result)($moved, 1))->toStartWith('Účtenka je zapsaná jako náklad firmy')
        ->and($this->turns->costs())->toBe([
            ['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 200000, 'origin' => 'spoken'],
            ['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => $receipt, 'origin' => 'receipt_photo'],
        ]);
})->with(['jiná částka než náklad' => [210000], 'stejná částka jako náklad' => [200000]]);

it('po omylu ze shody částky jde fotka na pokyn k jinému nákladu a k odpojenému ji shoda nevrátí', function () {
    $trip = $this->turns->spoken(200000, 'cesta');
    $material = $this->turns->spoken(180000, 'materiál');
    $file = ($this->photo)('omyl-shodou');
    $this->turns->read($file, $this->turns->receipt(['total' => 200000, 'job' => 'job', 'job_id' => $this->scene->jobId]), said: 'Tady je účtenka.');
    expect($this->turns->costs()[0]['file_id'])->toBe($file);

    // Odpojení vrátí i materiál s cost_id; doložení bez cost_id vedle odpojené cesty nic samo nevybere.
    $turn = $this->turns->turn('Ne, k cestě nepatří, je to doklad k tomu materiálu.', [
        ($this->call)($file, ['mode' => 'detach']), ($this->call)($file, ['mode' => 'attach']), ($this->call)($file, ['cost_id' => $material]),
    ]);

    expect(($this->result)($turn))->toStartWith('Fotka je odpojená od nákladu (cost_id '.$trip.')')->toContain($material, '"description":"materiál"', '"total":"1 800 Kč"')
        ->and(($this->result)($turn, 1))->toStartWith('Nic se nezapsalo ani nepřipojilo.')->toContain($trip, $material, 'nechal odpojit')
        ->and(($this->result)($turn, 2))->toStartWith('Fotka je teď doklad u nákladu z věty (cost_id '.$material.')')->toContain('Zapsaná částka zůstala 1 800 Kč, na účtence je 2 000 Kč')
        ->and($this->turns->costs())->toBe([
            ['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 200000, 'origin' => 'spoken'],
            ['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 180000, 'origin' => 'spoken'],
        ])
        ->and(($this->events)('attached'))->toHaveCount(2)
        ->and(($this->events)('detached'))->toHaveCount(1);
});

it('odpojení jiné fotky od téhož nákladu nezruší, že se k němu první fotka sama nevrací', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $first = ($this->photo)('prvni');
    $second = ($this->photo)('druha');
    $reading = fn (): Reply => $this->turns->receipt(['total' => 200000, 'job' => 'job', 'job_id' => $this->scene->jobId]);
    $this->turns->read($first, $reading(), said: 'Účtenka.');
    $this->turns->read($first, input: ['mode' => 'detach'], said: 'Ta tam nepatří.');
    $this->turns->read($second, $reading(), ['cost_id' => $cost], 'Tahle k cestě patří.');
    $this->turns->read($second, input: ['mode' => 'detach'], said: 'Vlastně taky ne.');

    $unprompted = $this->turns->read($first, said: 'A ta první?');

    expect(($this->result)($unprompted))->toStartWith('Nic se nezapsalo ani nepřipojilo.')->toContain($cost, 'nechal odpojit')
        ->and($this->turns->costs())->toBe([['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 200000, 'origin' => 'spoken']])
        ->and(($this->events)('attached'))->toHaveCount(2);
});

it('doložení, odpojení a znovu doložení v jedné zprávě nevydá přehraný výsledek za vazbu', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $file = ($this->photo)('tam-a-zpet');

    $turn = $this->turns->turn('Doklad k cestě. Vlastně ne. Vlastně jo.', [
        ($this->call)($file, ['cost_id' => $cost]),
        $this->turns->receipt(['total' => 210000]),
        ($this->call)($file, ['mode' => 'detach']),
        ($this->call)($file, ['cost_id' => $cost]),
    ]);

    expect(($this->result)($turn))->toStartWith('Fotka je teď doklad u nákladu z věty')
        ->and(($this->result)($turn, 1))->toStartWith('Fotka je odpojená od nákladu')
        ->and(($this->result)($turn, 2))->toStartWith('Fotku se nepodařilo připojit k nákladu. Nic se nezměnilo.')
        ->and($this->turns->costs())->toBe([['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 200000, 'origin' => 'spoken']])
        ->and(($this->events)('attached'))->toHaveCount(1);

    // Další zpráva je nový pokyn: doložení projde a přepsání částky hlídá proti téhle zprávě, ne proti té první.
    $again = $this->turns->turn('Tak ji k cestě dej.', [($this->call)($file, ['cost_id' => $cost]), ($this->call)($file, ['mode' => 'use_receipt_amount'])]);

    expect(($this->result)($again))->toStartWith('Fotka je teď doklad u nákladu z věty')
        ->and(($this->result)($again, 1))->toStartWith('Částku jsem nepřepsala')
        ->and($this->turns->costs())->toBe([['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 200000, 'origin' => 'spoken']]);
});

it('odpojení po přepsání částky vrátí původní částku a samostatnou účtenku neodpojí', function () {
    $cost = $this->turns->spoken(200000, 'cesta');
    $file = ($this->photo)('prepsana');
    $this->turns->read($file, $this->turns->receipt(['total' => 150000]), ['cost_id' => $cost], 'Doklad k cestě.');
    $this->turns->read($file, input: ['mode' => 'use_receipt_amount'], said: 'Vezmi to podle účtenky.');
    expect($this->turns->costs()[0])->toMatchArray(['file_id' => $file, 'total' => 150000]);

    $detached = $this->turns->read($file, input: ['mode' => 'detach'], said: 'Moment, ta účtenka k cestě vůbec nepatří.');

    expect(($this->result)($detached))->toContain('jeho částka je zpátky, jak byla před opravou', '"total":"2 000 Kč"')
        ->and($this->turns->costs())->toBe([['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 200000, 'origin' => 'spoken']])
        ->and(($this->events)('detached')[0]['payload'])->toEqual([
            'file_id' => $file, 'previous_total' => 150000, 'previous_currency' => 'czk', 'total' => 200000, 'currency' => 'czk',
        ]);

    $receipt = ($this->photo)('samostatna');
    $this->turns->read($receipt, $this->turns->receipt(['total' => 70000, 'job' => 'job', 'job_id' => $this->scene->jobId]), ['mode' => 'new'], 'Nový nákup.');
    $this->turns->read($receipt, input: ['mode' => 'new'], said: 'Nový nákup.');
    $standalone = $this->turns->read($receipt, input: ['mode' => 'detach'], said: 'Tu účtenku odpoj.');
    $moved = $this->turns->read($receipt, input: ['cost_id' => $cost], said: 'Dej ji k té cestě.');

    expect(($this->result)($standalone))->toStartWith('K téhle fotce už náklad zapsaný je')->toContain('odpojit ji, doložit jinam')
        ->and(($this->result)($moved))->toBe(($this->result)($standalone))
        ->and(array_column($this->turns->costs(), 'file_id'))->toBe([null, $receipt])
        ->and(($this->events)('detached'))->toHaveCount(1);
});

it('dvě fotky v jednom tahu k dvěma nákladům se nezamění', function () {
    $trip = $this->turns->spoken(200000, 'cesta');
    $material = $this->turns->spoken(80000, 'materiál');
    $tripPhoto = ($this->photo)('doklad-cesta');
    $materialPhoto = ($this->photo)('doklad-material');

    $turn = $this->turns->turn('Doklad k té cestě a doklad k materiálu.', [
        ($this->call)($tripPhoto),
        $this->turns->receipt(['total' => 210000, 'job' => 'job', 'job_id' => $this->scene->jobId]),
        ($this->call)($materialPhoto),
        $this->turns->receipt(['total' => 80000, 'job' => 'job', 'job_id' => $this->scene->jobId]),
        ($this->call)($tripPhoto, ['cost_id' => $trip]),
    ]);

    expect(($this->result)($turn))->toStartWith('Nic se nezapsalo ani nepřipojilo.')->toContain($trip, $material)
        ->and(($this->result)($turn, 1))->toStartWith('Fotka je teď doklad u nákladu z věty (cost_id '.$material.')')
        ->and(($this->result)($turn, 2))->toStartWith('Fotka je teď doklad u nákladu z věty (cost_id '.$trip.')')->toContain('na účtence je 2 100 Kč')
        ->and($this->turns->costs())->toBe([
            ['file_id' => $tripPhoto, 'job_id' => $this->scene->jobId, 'total' => 200000, 'origin' => 'spoken'],
            ['file_id' => $materialPhoto, 'job_id' => $this->scene->jobId, 'total' => 80000, 'origin' => 'spoken'],
        ]);
});

it('cizí, vymyšlený ani obsazený cíl fotku nepřipojí a fotku kvůli němu nečte', function () {
    $cost = $this->turns->spoken();
    $other = Appointments::scene(phone: '602999888');
    $foreign = CompanyActions::string(CompanyActions::run($other->company, new RecordCost(
        CostOrigin::Spoken, null, $other->jobId, null, null, 123450, 'CZK', null, [], 'cizí',
    ), actor: $other->tradesman())->data['cost_id'] ?? null, 'Chybí cizí náklad.');
    $otherJob = Jobs::create($this->scene->company, People::create($this->scene->company, 'Nová zákaznice', '+420602555998'), 'Jiná zakázka');
    $file = ($this->photo)('cil');

    $turn = $this->turns->turn('Doklad k cestě.', [
        ($this->call)($file, ['cost_id' => $foreign]),
        ($this->call)($file, ['cost_id' => (string) Str::uuid7()]),
        ($this->call)($file, ['cost_id' => 'cost_cesta_novakova']),
        ($this->call)($file, ['cost_id' => $cost, 'mode' => 'new']),
        ($this->call)($file, ['cost_id' => $cost, 'job_id' => $otherJob]),
    ]);

    expect(array_slice(ReplyTurns::results($turn), 0, 4))->toBe([
        [ReadReceiptTool::NO_TARGET, true], [ReadReceiptTool::NO_TARGET, true], [ReadReceiptTool::NO_TARGET, true], [ReadReceiptTool::INVALID_TARGET, true],
    ])
        ->and(($this->result)($turn, 4))->toStartWith('Nic se nezměnilo: tenhle náklad už doklad má, nebo patří k jiné zakázce')
        ->and(($this->paid)($turn))->toBeFalse()
        ->and($this->turns->costs())->toBe([['file_id' => null, 'job_id' => $this->scene->jobId, 'total' => 123450, 'origin' => 'spoken']])
        ->and(CompanyActions::count($other->company, 'costs'))->toBe(1);

    // Náklad, který už doklad má, druhou fotku nevezme.
    $this->turns->read($file, $this->turns->receipt(), ['cost_id' => $cost]);
    $second = $this->turns->read(($this->photo)('druha-fotka'), input: ['cost_id' => $cost], said: 'A tahle k ní taky.');

    expect(($this->result)($second))->toStartWith('Nic se nezměnilo: tenhle náklad už doklad má')
        ->and($this->turns->costs()[0]['file_id'])->toBe($file)
        ->and(($this->events)('attached'))->toHaveCount(1);
});
