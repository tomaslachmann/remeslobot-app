<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AddPriceListItem\AddPriceListItemTool;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\EditPriceListItem\EditPriceListItemTool;
use App\Domain\Assistant\Tools\ReadPriceList\PhotoItemsCard;
use App\Domain\Assistant\Tools\ReadPriceList\ReadPriceListTool;
use App\Domain\Assistant\Tools\RetirePriceListItem\RetirePriceListItemTool;
use App\Domain\Conversation\Kinds\FileUser\ConversationFiles;
use App\Domain\Files\Files;
use App\Domain\Files\ScanStatus;
use App\Domain\PriceList\Actions\RecordPricePhoto;
use App\Domain\PriceList\Photos\PricePhotoReader;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\Commands\ConfirmPriceListItems\ConfirmPriceListItemsCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\Withdrawals\PhotoPrices\UnclearPhotoPricesWithdrawal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Files\FileFixtures;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Signatures\DeviceKey;

/*
 * Ceník z fotky staré faktury (#63) přes šev tahu s fake modelem: Bára zavolá `read_price_list`, fotku přečte druhé
 * volání modelu a kód založí JEDNU kartu se seznamem položek a jedním podpisem.
 *
 * | Situace | Ceník | Karta |
 * |---|---|---|
 * | úplné řádky | nepotvrzené, původ z fotky, cena v základu firmy | jedna pro všechny; po podpisu všechny potvrzené |
 * | ceny na dokladu v jiném základu | přepočtené dnešní sazbou, i u starého dokladu | text karty říká přepočtenou cenu |
 * | základ nebo sazbu nejde poznat | nic, ani čitelné řádky | žádná; po odpovědi řemeslníka jedna, fotka se nečte znovu |
 * | nečitelný řádek, osobní údaj v názvu, jednotka mimo výčet | nezapíše se | Bára dostane, co a proč |
 * | oprava nebo vyřazení položky větou | opravená / vyřazená bez podpisu | nová verze téže karty |
 * | tah skončil po uložení čtení nebo po zápisu položek | další volání dopíše zbytek | jedna |
 * | základ nebo sazba řečené až ke kartě | nepotvrzené přepočtené, opravené větou ne | nová verze, i po jednom údaji; když to nejde poznat, karta se stáhne a další věta vrátí celý seznam |
 * | vlastní vydaná faktura přes `read_receipt` | náklad nevznikne ani se nedoloží | Bára dostane, že ji vystavila firma |
 * | stejná fotka od kolegy | beze změny | jeho vlastní, fotka se nečte znovu |
 * | stejná fotka po rozhodnutí | beze změny | neobnoví se, Bára dostane stav položek |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->company = $this->scene->company;
    PriceList::vatPayer($this->company, true);
    $this->basis = fn (string $basis) => PriceList::run($this->company, new RunStatement('update companies set price_basis = ? where id = ?', [$basis, $this->company->id]), actor: $this->scene->tradesman());
    $this->line = fn (string $name = 'Kotvení lišt', string $unit = 'metre', int|float|null $price = 40.5, array $fields = []): array => ['name' => $name, 'name_is_generic' => true, 'unit' => $unit, 'unit_not_listed' => false, 'unit_price' => $price, 'vat_percent' => 21, ...$fields];
    $this->document = fn (array $lines, array $fields = []): array => ['is_document' => true, 'currency' => 'CZK', 'price_basis' => 'net', 'issued_on' => '2026-05-04', 'lines' => $lines, ...$fields];
    $this->ask = function (string $tool, array $input, array $replies = []): string {
        $model = $this->turns->turn('Nauč se z téhle faktury ceník.', [Reply::withToolCall($tool, $input), ...$replies]);
        $result = ReceiptTurns::result($model);
        Turns::drainEvents();

        return $result;
    };
    $this->read = fn (string $file, ?array $reading = null, array $input = []): string => ($this->ask)(ReadPriceListTool::NAME, ['file_id' => $file, ...$input], $reading === null ? [] : [Reply::withText(json_encode($reading, JSON_THROW_ON_ERROR))]);
    $this->change = function (string $tool, string $name, array $input = []): string {
        $id = ($this->items)()[$name]->id;
        BlindFake::knows($id, 'položka ceníku z fotky; Bára ji v rozhovoru najde přes search_records, test ten krok vynechává');

        return ($this->ask)($tool, ['price_list_item_id' => $id, ...$input]);
    };
    $this->edit = fn (string $name, array $input): string => ($this->change)(EditPriceListItemTool::NAME, $name, ['name' => null, 'unit' => null, 'unit_price' => null, 'vat_code' => null, 'price_basis' => null, ...$input]);
    $this->items = fn () => collect(PriceList::all($this->company->id))->keyBy('name');
    $this->cards = fn (string $command = ConfirmPriceListItemsCommand::NAME, ?string $status = null) => CompanyContext::run($this->company->id, fn () => DB::table('proposals')
        ->where('payload->command->type', $command)->when($status, fn ($query) => $query->where('status', $status))->orderBy('created_at')->orderBy('id')->get());
    $this->text = fn (): string => json_decode(($this->cards)(status: 'pending')->sole()->payload, true)['text'];
    $this->calls = fn () => CompanyContext::run($this->company->id, fn () => DB::table('model_calls')->where('purpose', PricePhotoReader::PURPOSE)->get());
    $this->answer = function (string $decision): void {
        $card = ($this->cards)(status: 'pending')->sole();
        $signature = DeviceKey::registeredFor($this->scene->workerId)->sign(ProposalSignature::message($this->company->id, $card->id, $card->payload_hash, ['decision' => $decision]));
        Proposals::answer($this->company, $this->scene->workerId, $card->id, ['decision' => $decision], $decision === 'approve' ? new DeviceSignature($card->payload_hash, $signature) : null);
        Turns::drainEvents();
    };
});

afterEach(fn () => Turns::repairInserts());

it('všechny položky z fotky jsou na jedné kartě a jeden podpis je potvrdí', function () {
    $bytes = FileFixtures::png('faktura');
    $result = ($this->read)($this->turns->photo($bytes), ($this->document)([($this->line)(), ($this->line)('Montáž', 'hour', 550)]));
    $card = ($this->cards)()->sole();

    expect(($this->text)())->toBe("Uložit do ceníku tyhle položky z fotky?\n- Kotvení lišt za 40,50 Kč/m bez DPH, DPH 21 %\n- Montáž za 550 Kč/h bez DPH, DPH 21 %")
        ->and($result)->toContain(($this->text)())
        ->and($card->requires_signature)->toBeTrue()
        ->and(($this->cards)(ConfirmPriceListItemCommand::NAME))->toBeEmpty()
        ->and(($this->items)()->map(fn ($item) => [$item->unit->value, $item->unit_price, $item->vat_code, $item->state, $item->origin])->all())->toBe([
            'Kotvení lišt' => ['metre', 4050, 'standard', PriceListItemState::Unconfirmed, PriceListItemOrigin::Photo],
            'Montáž' => ['hour', 55000, 'standard', PriceListItemState::Unconfirmed, PriceListItemOrigin::Photo],
        ]);

    $call = ($this->calls)()->sole();
    $image = json_decode($call->request, true)['messages'][0]['content'][0];
    expect($image['kind'])->toBe('image')->and($image['ref'])->not->toBeEmpty()->and($image['sha256'])->toBe(hash('sha256', $bytes))
        ->and($call->request)->not->toContain(base64_encode($bytes), 'base64');

    ($this->answer)('approve');

    expect(($this->items)()->map(fn ($item) => [$item->state, $item->origin])->unique()->values()->all())->toBe([[PriceListItemState::Confirmed, PriceListItemOrigin::Photo]]);
});

it('když se položka změnila mimo kartu, podpis nepotvrdí žádnou a další přečtení dá kartu znovu', function () {
    $file = $this->turns->png('zmena');
    ($this->read)($file, ($this->document)([($this->line)(), ($this->line)('Montáž', 'hour', 550)]));
    PriceList::correct($this->company, ($this->items)()['Montáž']->id, 'Montáž', 'hour', 60000, 'standard', actor: $this->scene->tradesman());
    ($this->answer)('approve');

    expect(($this->items)()->pluck('state')->unique()->all())->toBe([PriceListItemState::Unconfirmed]);

    ($this->read)($file);

    expect(($this->text)())->toContain('Kotvení lišt za 40,50 Kč/m', 'Montáž za 600 Kč/h')->and(($this->calls)())->toHaveCount(1);
});

it('cenu z dokladu přepočte do základu firmy dnešní sazbou, i u starého dokladu', function (bool $payer, string $company, string $document, array $line, string $issued, int $price, ?string $vat, string $spoken) {
    PriceList::vatPayer($this->company, $payer);
    ($this->basis)($company);
    ($this->read)($this->turns->png('zaklad'), ($this->document)([($this->line)('Montáž', 'hour', $line[0], ['vat_percent' => $line[1]])], ['price_basis' => $document, 'issued_on' => $issued]));

    expect(($this->items)()['Montáž'])->unit_price->toBe($price)->vat_code->toBe($vat)
        ->and(($this->text)())->toContain("Montáž za {$spoken}");
})->with([
    's DPH do cen bez DPH' => [true, 'net', 'gross', [121, 21], '2026-05-04', 10000, 'standard', '100 Kč/h bez DPH, DPH 21 %'],
    'bez DPH do cen s DPH' => [true, 'gross', 'net', [100, 21], '2026-05-04', 12100, 'standard', '121 Kč/h včetně DPH 21 %'],
    'stejný základ se nemění' => [true, 'gross', 'gross', [121, 21], '2026-05-04', 12100, 'standard', '121 Kč/h včetně DPH 21 %'],
    'doklad z roku 2023 bez DPH do cen s DPH' => [true, 'gross', 'net', [100, 15], '2023-05-04', 11200, 'reduced', '112 Kč/h včetně DPH 12 %'],
    'doklad z roku 2023 s DPH do cen bez DPH' => [true, 'net', 'gross', [115, 15], '2023-05-04', 10268, 'reduced', '102,68 Kč/h bez DPH, DPH 12 %'],
    'neplátce s vlastním dokladem bez DPH' => [false, 'net', 'no_vat', [100, null], '2026-05-04', 10000, null, '100 Kč/h, bez DPH'],
    'neplátce se starým dokladem plátce' => [false, 'net', 'net', [100, 21], '2026-05-04', 12100, null, '121 Kč/h, bez DPH'],
]);

it('když základ nebo sazbu nejde poznat, nezapíše nic; po odpovědi řemeslníka dá kartu bez dalšího čtení', function (array $document, array $line, array $unknown, array $said, int $price) {
    $file = $this->turns->png('nejasna');
    $result = ($this->read)($file, ($this->document)([($this->line)(), ($this->line)('Montáž', 'hour', 121, $line)], $document));

    expect($result)->toContain('nic nezapsalo', 'Montáž', '121 Kč', ...$unknown)
        ->and(PriceList::all($this->company->id))->toBeEmpty()->and(($this->cards)())->toBeEmpty();

    ($this->read)($file, input: $said);

    expect(($this->items)()['Montáž']->unit_price)->toBe($price)
        ->and(($this->items)())->toHaveCount(2)
        ->and(($this->cards)())->toHaveCount(1)
        ->and(($this->calls)())->toHaveCount(1);
})->with([
    'základ' => [['price_basis' => 'unclear'], [], ['price_basis'], ['price_basis' => 'gross'], 10000],
    'doklad neplátce, firma je teď plátce' => [['price_basis' => 'no_vat'], [], ['price_basis'], ['price_basis' => 'net'], 12100],
    'sazba' => [[], ['vat_percent' => null], ['vat_code'], ['vat_code' => 'reduced'], 12100],
    'sazba 10 % z roku 2023, dnešní nejde poznat' => [['issued_on' => '2023-05-04'], ['vat_percent' => 10], ['dnešní sazba', 'vat_code'], ['vat_code' => 'reduced'], 12100],
    'sazba, která v den dokladu neplatila' => [[], ['vat_percent' => 15], ['vat_code'], ['vat_code' => 'reduced'], 12100],
]);

it('řádek, který nejde použít, se neuloží a Bára dostane proč; název s osobním údajem nejde ven', function () {
    $file = $this->turns->png('necitelna');
    $result = ($this->read)($file, ($this->document)([
        ($this->line)(),
        ($this->line)('Lak', 'litre', null),
        ($this->line)('Montáž u p. Nováka', 'hour', 550, ['name_is_generic' => false]),
        ($this->line)('Doprava', fields: ['unit' => null, 'unit_not_listed' => true]),
    ]));
    $stored = CompanyContext::run($this->company->id, fn () => DB::table('price_list_photos')->value('reading'));

    expect(($this->items)()->keys()->all())->toBe(['Kotvení lišt'])
        ->and($result)->toContain('Lak', 'unit_price_unreadable', 'name_has_personal_data', 'Doprava', 'unit_not_listed')
        ->and($result.$stored)->not->toContain('Novák')
        ->and(($this->text)())->toBe("Uložit do ceníku tuhle položku z fotky?\n- Kotvení lišt za 40,50 Kč/m bez DPH, DPH 21 %");

    // Doplněný řádek jde běžnou cestou, s vlastní kartou.
    ($this->ask)(AddPriceListItemTool::NAME, ['name' => 'Lak', 'unit' => 'litre', 'unit_price' => 300, 'vat_code' => null]);
    expect(($this->items)()['Lak']->origin)->toBe(PriceListItemOrigin::Conversation)
        ->and(($this->cards)(ConfirmPriceListItemCommand::NAME))->toHaveCount(1)
        ->and(($this->cards)())->toHaveCount(1);
});

it('oprava a vyřazení položky větou dají novou verzi téže karty, vyřazení bez podpisu', function () {
    ($this->read)($this->turns->png('uprava'), ($this->document)([($this->line)(), ($this->line)('Montáž', 'hour', 550), ($this->line)('Doprava', 'kilometre', 12)]));

    ($this->edit)('Montáž', ['unit_price' => 600]);
    expect(($this->text)())->toContain('Kotvení lišt', 'Montáž za 600 Kč/h', 'Doprava');

    ($this->change)(RetirePriceListItemTool::NAME, 'Doprava');
    expect(($this->text)())->toContain('Kotvení lišt', 'Montáž za 600 Kč/h')->not->toContain('Doprava')
        ->and(($this->items)()['Doprava']->state)->toBe(PriceListItemState::Retired)
        ->and(($this->cards)())->toHaveCount(3)
        ->and(($this->cards)(ConfirmPriceListItemCommand::NAME))->toBeEmpty()
        ->and(($this->cards)('retire_price_list_item'))->toBeEmpty();

    ($this->answer)('approve');
    expect(($this->items)()->map(fn ($item) => $item->state)->all())->toBe(['Kotvení lišt' => PriceListItemState::Confirmed, 'Montáž' => PriceListItemState::Confirmed, 'Doprava' => PriceListItemState::Retired]);
});

it('vyřazení poslední položky kartu stáhne', function () {
    ($this->read)($this->turns->png('jedina'), ($this->document)([($this->line)()]));

    expect(($this->change)(RetirePriceListItemTool::NAME, 'Kotvení lišt'))->toContain(PhotoItemsCard::EMPTY)
        ->and(($this->cards)(status: 'pending'))->toBeEmpty();
});

it('vyřazení poslední položky ze stažené karty netvrdí, že ji řemeslník vyřídil', function () {
    ($this->read)($this->turns->png('jedina-stazena'), ($this->document)([($this->line)()]));
    ($this->ask)(EditPriceListItemTool::NAME, ['price_list_item_id' => null, 'name' => null, 'unit' => null, 'unit_price' => null, 'vat_code' => null, 'price_basis' => 'gross']);
    $basis = ($this->cards)('set_price_basis')->sole();
    $signature = DeviceKey::registeredFor($this->scene->workerId)->sign(ProposalSignature::message($this->company->id, $basis->id, $basis->payload_hash, ['decision' => 'approve']));
    Proposals::answer($this->company, $this->scene->workerId, $basis->id, ['decision' => 'approve'], new DeviceSignature($basis->payload_hash, $signature));
    Turns::drainEvents();
    expect(($this->cards)()->sole()->status)->toBe('withdrawn');

    expect(($this->change)(RetirePriceListItemTool::NAME, 'Kotvení lišt'))->toContain(PhotoItemsCard::EMPTY)->not->toContain(CommandCards::DECIDED_MEANWHILE)
        ->and(($this->items)()['Kotvení lišt']->state)->toBe(PriceListItemState::Retired);
});

it('položka, která na kartě fotky čeká, nedostane větou vlastní kartu', function () {
    ($this->read)($this->turns->png('dvakrat'), ($this->document)([($this->line)(), ($this->line)('Montáž', 'hour', 550)]));

    $result = ($this->ask)(AddPriceListItemTool::NAME, ['name' => 'Montáž', 'unit' => 'hour', 'unit_price' => 550, 'vat_code' => null]);

    expect($result)->toContain(AddPriceListItemTool::WAITING_WITH_PHOTO)
        ->and(($this->cards)(ConfirmPriceListItemCommand::NAME))->toBeEmpty()
        ->and(($this->cards)())->toHaveCount(1);
});

it('položku, která v ceníku už je, nepřepíše: nepotvrzenou se stejnou cenou dá na kartu, u ostatních řekne rozdíl', function () {
    $actor = $this->scene->tradesman();
    PriceList::add($this->company, 'Kotvení lišt', 'metre', 4050, 'standard', actor: $actor);
    PriceList::add($this->company, 'Montáž', 'hour', 50000, 'standard', actor: $actor);
    $result = ($this->read)($this->turns->png('stara'), ($this->document)([($this->line)(), ($this->line)('Montáž', 'hour', 550)]));

    expect($result)->toContain('500 Kč/h', '550 Kč/h', 'unconfirmed')
        ->and(($this->text)())->toContain('Kotvení lišt')->not->toContain('Montáž')
        ->and(($this->items)()['Montáž']->unit_price)->toBe(50000)
        ->and(($this->items)())->toHaveCount(2);
});

it('přerušené čtení se dokončí další zprávou: chybějící položky dopíše, kartu dá jednu', function () {
    $bytes = FileFixtures::png('preruseno');
    $file = $this->turns->photo($bytes);
    // Stav, jaký zůstane po pádu v půlce zápisu položek: uložené čtení, jedna zapsaná položka, žádná karta.
    $line = fn (string $name, string $unit, int $price): array => ['name' => $name, 'unit' => $unit, 'unit_price' => $price, 'vat_percent' => 21, 'problems' => []];
    $reading = ['is_document' => true, 'foreign_currency' => false, 'price_basis' => 'net', 'issued_on' => '2026-05-04', 'lines' => [$line('Kotvení lišt', 'metre', 4050), $line('Montáž', 'hour', 55000)]];
    PriceList::run($this->company, new RecordPricePhoto($file, hash('sha256', $bytes), $reading), actor: $this->scene->tradesman());
    PriceList::add($this->company, 'Kotvení lišt', 'metre', 4050, 'standard', PriceListItemOrigin::Photo, $this->scene->tradesman());

    ($this->read)($file);

    expect(($this->items)()->keys()->all())->toBe(['Kotvení lišt', 'Montáž'])
        ->and(($this->text)())->toContain('Kotvení lišt', 'Montáž')
        ->and(($this->calls)())->toBeEmpty();
});

it('stejná fotka: čekající karta zůstane, po rozhodnutí se neobnoví a Bára dostane stav položek', function (string $decision, string $state) {
    $bytes = FileFixtures::png('znovu');
    ($this->read)($this->turns->photo($bytes), ($this->document)([($this->line)()]));
    ($this->read)($this->turns->photo($bytes));
    expect(($this->cards)())->toHaveCount(1);

    ($this->answer)($decision);
    $result = ($this->read)($this->turns->photo($bytes));

    expect($result)->toContain('už řemeslník rozhodl', 'Kotvení lišt', $state)
        ->and(($this->cards)())->toHaveCount(1)
        ->and(($this->calls)())->toHaveCount(1);
})->with(['schválená' => ['approve', 'confirmed'], 'zamítnutá' => ['decline', 'unconfirmed']]);

it('základ nebo sazbu řečené až ke kartě přepočte do nové verze karty, položku opravenou větou nechá', function (array $said, string $changed, string $edited) {
    $file = $this->turns->png('dodatecne');
    ($this->read)($file, ($this->document)([($this->line)('Montáž', 'hour', 121), ($this->line)('Doprava', 'kilometre', 12.1)]));
    ($this->edit)('Doprava', ['unit_price' => 15]);
    $result = ($this->read)($file, input: $said);

    expect(($this->text)())->toContain($changed, $edited)
        ->and($result)->toContain($changed, 'Nepřepočítaly se', 'Doprava')
        ->and(($this->cards)())->toHaveCount(3)
        ->and(($this->calls)())->toHaveCount(1)
        // Přepočtená cena je pořád z fotky, řečená větou už ne.
        ->and(($this->items)()['Montáž']->origin)->toBe(PriceListItemOrigin::Photo)
        ->and(($this->items)()['Doprava']->origin)->toBe(PriceListItemOrigin::Conversation);

    // Oprava zpátky jde stejně: přepočtená cena pořád vychází z dokladu.
    ($this->read)($file, input: ['price_basis' => 'net', 'vat_code' => 'standard']);
    expect(($this->text)())->toContain('Montáž za 121 Kč/h bez DPH, DPH 21 %', $edited);
})->with([
    'ceny byly s DPH' => [['price_basis' => 'gross'], 'Montáž za 100 Kč/h bez DPH, DPH 21 %', 'Doprava za 15 Kč/km bez DPH, DPH 21 %'],
    'jiná sazba' => [['vat_code' => 'reduced'], 'Montáž za 121 Kč/h bez DPH, DPH 12 %', 'Doprava za 15 Kč/km bez DPH, DPH 21 %'],
]);

it('základ a sazbu řečené postupně, každou jiným voláním, sečte', function (?int $percent, array $first, array $second) {
    $file = $this->turns->png('postupne');
    ($this->read)($file, ($this->document)([($this->line)('Montáž', 'hour', 121, ['vat_percent' => $percent])]), $percent === null ? $first : []);
    ($this->read)($file, input: $first);
    ($this->read)($file, input: $second);

    expect(($this->text)())->toContain('Montáž za 108,04 Kč/h bez DPH, DPH 12 %')
        ->and(($this->items)()['Montáž'])->unit_price->toBe(10804)->vat_code->toBe('reduced')
        ->and(($this->calls)())->toHaveCount(1);
})->with([
    'nejdřív základ' => [21, ['price_basis' => 'gross'], ['vat_code' => 'reduced']],
    'nejdřív sazba' => [21, ['vat_code' => 'reduced'], ['price_basis' => 'gross']],
    'doklad bez sazby' => [null, ['vat_code' => 'reduced'], ['price_basis' => 'gross']],
]);

it('cena opravená větou už není z fotky a kartou fotky se potvrdí dál', function () {
    ($this->read)($this->turns->png('oprava-ceny'), ($this->document)([($this->line)(), ($this->line)('Montáž', 'hour', 550)]));
    ($this->edit)('Kotvení lišt', ['unit_price' => 99]);
    ($this->answer)('approve');

    expect(($this->items)()->map(fn ($item) => [$item->unit_price, $item->state, $item->origin])->all())->toBe([
        'Kotvení lišt' => [9900, PriceListItemState::Confirmed, PriceListItemOrigin::Conversation],
        'Montáž' => [55000, PriceListItemState::Confirmed, PriceListItemOrigin::Photo],
    ]);
});

it('cenu opravenou větou nepřepočte, ani když se náhodou rovná jinému přepočtu z dokladu', function () {
    $file = $this->turns->png('shoda');
    ($this->read)($file, ($this->document)([($this->line)('Montáž', 'hour', 121)]));
    ($this->edit)('Montáž', ['unit_price' => 100]);

    expect(($this->read)($file, input: ['vat_code' => 'reduced']))->toContain('Nepřepočítaly se', 'Montáž')
        ->and(($this->text)())->toContain('Montáž za 100 Kč/h bez DPH, DPH 21 %');
});

it('když po řečené sazbě nejde poznat, kterých položek se týká, karta se starou cenou nečeká', function () {
    $file = $this->turns->png('vic-sazeb');
    ($this->read)($file, ($this->document)([($this->line)(), ($this->line)('Montáž', 'hour', 550, ['vat_percent' => 12])]));
    $result = ($this->read)($file, input: ['vat_code' => 'reduced']);

    expect($result)->toContain('nepřepočítaly', 'doklad má různé')
        ->and(($this->cards)(status: 'pending'))->toBeEmpty()
        ->and(($this->items)()['Kotvení lišt'])->unit_price->toBe(4050)->vat_code->toBe('standard');

    ($this->read)($file);
    expect(($this->text)())->toContain('Kotvení lišt', 'Montáž');
});

it('po stažení kvůli nejasné sazbě dá oprava jedné položky zase jednu kartu se všemi, s už jasným základem', function (array $said, string $rest) {
    $file = $this->turns->png('jen-montaze');
    ($this->read)($file, ($this->document)([($this->line)('Kotvení lišt', 'metre', 121), ($this->line)('Montáž', 'hour', 560, ['vat_percent' => 12])]));
    ($this->read)($file, input: ['vat_code' => 'standard', ...$said]);
    $withdrawal = json_decode(($this->cards)()->sole()->withdrawal, true);
    expect($withdrawal['reason'])->toBe(UnclearPhotoPricesWithdrawal::NAME)
        ->and($withdrawal['facts'])->toEqual(['missing' => ['vat_code_scope'], 'price_basis' => $said['price_basis'] ?? null, 'vat_code' => null]);

    ($this->edit)('Montáž', ['vat_code' => 'standard', 'unit_price' => 500]);

    expect(($this->text)())->toBe("Uložit do ceníku tyhle položky z fotky?\n- Kotvení lišt za {$rest} bez DPH, DPH 21 %\n- Montáž za 500 Kč/h bez DPH, DPH 21 %")
        ->and(($this->cards)(ConfirmPriceListItemCommand::NAME))->toBeEmpty();
    ($this->read)($file);
    expect(($this->cards)())->toHaveCount(2)->and(($this->cards)(status: 'pending'))->toHaveCount(1);

    // Karta ví, podle čeho jsou ceny teď: vzít základ zpátky jde i po stažení.
    ($this->read)($file, input: ['price_basis' => 'net']);
    expect(($this->text)())->toContain('Kotvení lišt za 121 Kč/m', 'Montáž za 500 Kč/h');
})->with([
    'jen sazba' => [[], '121 Kč/m'],
    'sazba i základ' => [['price_basis' => 'gross'], '100 Kč/m'],
]);

it('stejnou fotku od kolegy v jeho rozhovoru modelu podruhé nepošle', function () {
    $bytes = FileFixtures::png('spolecna');
    ($this->read)($this->turns->photo($bytes), ($this->document)([($this->line)()]));
    $this->turns = $this->turns->colleague();
    $result = ($this->read)($this->turns->photo($bytes));

    // Kartu v cizím rozhovoru kolega nevidí, dostane vlastní; položka v ceníku je pořád jedna.
    expect($result)->toContain('Kotvení lišt za 40,50 Kč/m')
        ->and(($this->calls)())->toHaveCount(1)
        ->and(($this->items)())->toHaveCount(1)
        ->and(($this->cards)(status: 'pending')->pluck('subject_id')->unique())->toHaveCount(2);
});

it('druhá, jiná fotka se přečte zvlášť a dostane vlastní kartu', function () {
    ($this->read)($this->turns->png('prvni'), ($this->document)([($this->line)()]));
    ($this->read)($this->turns->png('druha'), ($this->document)([($this->line)('Montáž', 'hour', 550)]));

    expect(($this->calls)())->toHaveCount(2)
        ->and(($this->cards)(status: 'pending'))->toHaveCount(2)
        ->and(($this->items)()->keys()->all())->toBe(['Kotvení lišt', 'Montáž']);
});

it('když jsou všechny položky v ceníku s jinou cenou, řekne jen rozdíl', function () {
    PriceList::add($this->company, 'Montáž', 'hour', 50000, 'standard', actor: $this->scene->tradesman());

    expect(($this->read)($this->turns->png('vse-v-ceniku'), ($this->document)([($this->line)('Montáž', 'hour', 550)])))
        ->toContain('500 Kč/h', '550 Kč/h')->not->toContain(PhotoItemsCard::EMPTY)
        ->and(($this->cards)())->toBeEmpty();
});

it('čtení bez položek se neukládá, další pokus fotku přečte znovu', function () {
    $file = $this->turns->png('omyl');
    ($this->read)($file, ($this->document)([]));
    ($this->read)($file, ($this->document)([($this->line)()]));

    expect(($this->text)())->toContain('Kotvení lišt')->and(($this->calls)())->toHaveCount(2);
});

it('potvrzenou položku vyřadí jen karta s podpisem, i když je ještě na čekající kartě fotky', function () {
    ($this->read)($this->turns->png('potvrzena'), ($this->document)([($this->line)(), ($this->line)('Montáž', 'hour', 550)]));
    PriceList::acceptSignatures();
    PriceList::confirm($this->company, ($this->items)()['Montáž']->id, actor: $this->scene->tradesman());
    ($this->change)(RetirePriceListItemTool::NAME, 'Montáž');

    expect(($this->cards)('retire_price_list_item', 'pending'))->toHaveCount(1)
        ->and(($this->items)()['Montáž']->state)->toBe(PriceListItemState::Confirmed);
});

it('vlastní vydaná faktura přes read_receipt náklad nezapíše ani nedoloží, cizí ano', function (?string $supplier, bool $attach, bool $own) {
    PriceList::run($this->company, new RunStatement('update companies set ico = ? where id = ?', ['27074358', $this->company->id]), actor: $this->scene->tradesman());
    $cost = $attach ? $this->turns->spoken() : null;
    $before = $this->turns->costIds();
    $model = $this->turns->turn('Tady je faktura.', [ReceiptTurns::call($this->turns->png('vydana'), $cost === null ? [] : ['cost_id' => $cost]), $this->turns->receipt(['supplier_ico' => $supplier])]);
    $result = ReceiptTurns::result($model);

    $own
        ? expect($result)->toContain('vystavila sama firma')->and($this->turns->costIds())->toBe($before)
        : expect($result)->not->toContain('vystavila sama firma')->and($this->turns->costIds())->toHaveCount(1);
})->with([
    'vlastní IČO s mezerami' => ['270 74 358', false, true],
    'vlastní faktura k nákladu z věty' => ['27074358', true, true],
    'cizí IČO' => ['00006947', false, false],
    'IČO na dokladu není' => [null, false, false],
]);

it('jiný dokument, cizí měna ani výstup mimo schéma nic nezapíšou', function (array $reading, string $said) {
    expect(($this->read)($this->turns->png('jina'), $reading))->toContain($said)
        ->and(PriceList::all($this->company->id))->toBeEmpty()->and(($this->cards)())->toBeEmpty();
})->with([
    'jiný dokument' => fn () => [['is_document' => false, 'currency' => 'CZK', 'price_basis' => 'unclear', 'issued_on' => null, 'lines' => [($this->line)()]], ReadPriceListTool::NOT_A_DOCUMENT],
    'cizí měna' => fn () => [($this->document)([($this->line)()], ['currency' => 'other']), ReadPriceListTool::FOREIGN_CURRENCY],
    'víc než 100 řádků' => fn () => [($this->document)(array_fill(0, 101, ($this->line)())), ReadPriceListTool::UNREADABLE],
    'bm mimo výčet jednotek' => fn () => [($this->document)([($this->line)(unit: 'bm')]), ReadPriceListTool::UNREADABLE],
]);

it('fotku v kontrole virů nebo v převodu z HEIC nepošle modelu a řekne, že se kontroluje', function (bool $heic) {
    $file = $this->turns->photo(FileFixtures::png('ceka'), $heic);
    if ($heic) {
        PriceList::run($this->company, new RunStatement("update file_objects set mime = 'image/heic'"), actor: $this->scene->tradesman());
    }

    expect(($this->read)($file))->toContain(ReadPriceListTool::SCANNING)->and(($this->calls)())->toBeEmpty();
})->with(['kontrola virů' => [false], 'převod HEIC' => [true]]);

it('fotku jiné firmy ani fotku kolegy z téže firmy nepřečte', function (bool $sameCompany) {
    $scene = $sameCompany ? null : Appointments::scene(phone: '602999888');
    $company = $scene === null ? $this->company : $scene->company;
    if ($scene === null) {
        $colleague = Companies::user();
        Companies::addMember($company, $colleague, 'member');
    }
    $owner = $scene?->tradesman() ?? Actor::tradesman($company->id, $colleague->id);
    app(ConversationFiles::class)->append($owner, (string) Str::uuid7(), FileFixtures::stream(FileFixtures::png('cizi')), null);
    $foreign = (string) CompanyContext::run($company->id, fn () => DB::table('files')->value('id'));
    app(Files::class)->recordScan(Actor::system($company->id), $foreign, ScanStatus::Clean);
    BlindFake::knows($foreign, 'test podvrženého ID mimo vlastní rozhovor');

    expect(($this->read)($foreign))->toContain(ReadPriceListTool::MISSING)->and(($this->calls)())->toBeEmpty();
})->with(['jiná firma' => [false], 'kolega' => [true]]);

it('po změně základu cen se karta stáhne a úprava jedné položky vrátí celý seznam; po rozhodnutí o něm už platí karty položek', function (string $decision) {
    ($this->read)($this->turns->png('zmena-zakladu'), ($this->document)([($this->line)(), ($this->line)('Montáž', 'hour', 550)]));
    $change = ($this->ask)(EditPriceListItemTool::NAME, ['price_list_item_id' => null, 'name' => null, 'unit' => null, 'unit_price' => null, 'vat_code' => null, 'price_basis' => 'gross']);
    expect($change)->toContain('ceny s DPH');
    $basis = ($this->cards)('set_price_basis')->sole();
    $signature = DeviceKey::registeredFor($this->scene->workerId)->sign(ProposalSignature::message($this->company->id, $basis->id, $basis->payload_hash, ['decision' => 'approve']));
    Proposals::answer($this->company, $this->scene->workerId, $basis->id, ['decision' => 'approve'], new DeviceSignature($basis->payload_hash, $signature));
    Turns::drainEvents();

    $withdrawn = ($this->cards)()->sole();
    expect($withdrawn->status)->toBe('withdrawn')
        ->and(json_decode($withdrawn->withdrawal, true)['facts'])->toBe(['item' => 'Kotvení lišt, Montáž', 'prices' => 's DPH']);

    ($this->edit)('Montáž', ['unit_price' => 560]);
    expect(($this->text)())->toBe("Uložit do ceníku tyhle položky z fotky?\n- Kotvení lišt za 40,50 Kč/m včetně DPH 21 %\n- Montáž za 560 Kč/h včetně DPH 21 %")
        ->and(($this->cards)(ConfirmPriceListItemCommand::NAME))->toBeEmpty();

    ($this->answer)($decision);
    if ($decision === 'approve') {
        ($this->change)(RetirePriceListItemTool::NAME, 'Montáž');
        expect(($this->cards)('retire_price_list_item', 'pending'))->toHaveCount(1);
    } else {
        ($this->edit)('Montáž', ['unit_price' => 600]);
        expect(($this->cards)(ConfirmPriceListItemCommand::NAME, 'pending'))->toHaveCount(1);
    }
    expect(($this->cards)(status: 'pending'))->toBeEmpty();
})->with(['approve', 'decline']);
