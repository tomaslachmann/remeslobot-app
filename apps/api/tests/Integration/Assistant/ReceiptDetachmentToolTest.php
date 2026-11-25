<?php

use App\Domain\Ai\Reply;
use Illuminate\Support\Facades\Cache;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Co platí po odpojení omylem doložené fotky (#1461) přes šev tahu s fake modelem: které náklady Bára z výsledku
 * odpojení zná, takže další krok provede v témže tahu, a čeho se týká značka „od tohohle nákladu ji řemeslník
 * nechal odpojit“. Samotné odpojení a návrat fotky na pokyn hlídá `ReceiptAttachmentToolTest`, akci
 * `CostReceiptActionsTest`.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->result = ReceiptTurns::result(...);
    $this->call = ReceiptTurns::call(...);
    // Účtenka na 2 000 Kč u zakázky scény: k nákladu „cesta“ za 2 000 Kč se bez pokynu připojí sama.
    $this->reading = fn (): Reply => $this->turns->receipt(['total' => 200000, 'job' => 'job', 'job_id' => $this->scene->jobId]);
    $this->cost = fn (int $total, ?string $file, string $origin = 'spoken'): array => ['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => $total, 'origin' => $origin];
});

afterEach(fn () => Turns::repairInserts());

it('náklady z výsledku odpojení Bára viděla, takže novou účtenku zapíše hned v témže tahu', function (bool $other) {
    $trip = $this->turns->spoken(200000, 'cesta');
    $glue = $other ? $this->turns->spoken(50000, 'lepidlo') : null;
    $file = $this->turns->png('omyl');
    $this->turns->read($file, ($this->reading)(), said: 'Tady je účtenka.');
    expect($this->turns->costs()[0])->toBe(($this->cost)(200000, $file));

    // Žádné volání mezi doložením a odpojením náklady neukázalo: zná je jen z výsledku odpojení.
    $turn = $this->turns->turn('Ne, k cestě nepatří, to je nový nákup materiálu.', [($this->call)($file, ['mode' => 'detach']), ($this->call)($file, ['mode' => 'new'])]);

    expect(($this->result)($turn))->toStartWith('Fotka je odpojená od nákladu (cost_id '.$trip.')')
        ->and(str_contains(($this->result)($turn), 'Jiný zapsaný náklad bez dokladu řemeslník nemá'))->toBe(! $other)
        ->and($glue === null || str_contains(($this->result)($turn), $glue))->toBeTrue()
        ->and(($this->result)($turn, 1))->toStartWith('Účtenka je zapsaná jako náklad firmy')
        ->and($this->turns->costs())->toBe([
            ($this->cost)(200000, null), ...($other ? [($this->cost)(50000, null)] : []), ($this->cost)(200000, $file, 'receipt_photo'),
        ]);
})->with(['odpojený náklad je jediný nedoložený' => [false], 'vedle něj je další nedoložený náklad' => [true]]);

it('značka odpojení patří dvojici fotka a náklad: jiná fotka se shodnou částkou se k nákladu připojí sama', function () {
    $trip = $this->turns->spoken(200000, 'cesta');
    $wrong = $this->turns->png('cizi-uctenka');
    $this->turns->read($wrong, ($this->reading)(), said: 'Tady je účtenka.');
    $this->turns->read($wrong, input: ['mode' => 'detach'], said: 'Ta k cestě nepatří.');
    expect($this->turns->costs())->toBe([($this->cost)(200000, null)]);

    $right = $this->turns->png('doklad-k-ceste');
    $attached = $this->turns->read($right, ($this->reading)(), said: 'Tady je ta správná.');

    expect(($this->result)($attached))->toStartWith('Fotka je teď doklad u nákladu z věty (cost_id '.$trip.')')
        ->and($this->turns->costs())->toBe([($this->cost)(200000, $right)])
        ->and($this->turns->events('attached'))->toHaveCount(2);
});

it('bez uloženého čtení fotky výsledek odpojení netvrdí, že jiný nedoložený náklad není', function () {
    $trip = $this->turns->spoken(200000, 'cesta');
    $glue = $this->turns->spoken(50000, 'lepidlo');
    $file = $this->turns->png('po-dni');
    $this->turns->read($file, ($this->reading)(), said: 'Tady je účtenka.');
    Cache::flush(); // Čtení fotky se drží den; pak ho odpojení nemá a ostatní náklady nezná.

    $detached = $this->turns->read($file, input: ['mode' => 'detach'], said: 'Ta k cestě nepatří.');

    expect(($this->result)($detached))->toStartWith('Fotka je odpojená od nákladu (cost_id '.$trip.')')
        ->toContain('zavolej read_receipt jen s tímhle file_id')
        ->not->toContain('Jiný zapsaný náklad bez dokladu řemeslník nemá', $glue);

    // Lepidlo tedy neviděla: nový zápis ho nejdřív ukáže, vedle odpojené cesty.
    $new = $this->turns->read($file, ($this->reading)(), ['mode' => 'new'], 'Je to nový nákup.');

    expect(($this->result)($new))->toStartWith('Nic se nezapsalo ani nepřipojilo.')->toContain($glue, $trip)
        ->and($this->turns->costs())->toBe([($this->cost)(200000, null), ($this->cost)(50000, null)]);
});
