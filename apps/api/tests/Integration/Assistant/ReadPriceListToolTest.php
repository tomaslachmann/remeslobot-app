<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ReadPriceList\ReadPriceListTool;
use App\Domain\Conversation\Kinds\FileUser\ConversationFiles;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Files\Files;
use App\Domain\Files\ScanStatus;
use App\Domain\PriceList\Photos\PricePhotoReader;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Files\FileFixtures;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Signatures\DeviceKey;

uses(CleanDatabase::class);

beforeEach(function () {
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->company = $this->scene->company;
    PriceList::vatPayer($this->company, true);
    $this->line = ['name' => 'Kotvení lišt', 'unit' => 'metre', 'unit_price' => 40.5];
    $this->read = function (string $file, ?array $reading = null) {
        $replies = [Reply::withToolCall(ReadPriceListTool::NAME, ['file_id' => $file])];
        if ($reading !== null) {
            $replies[] = Reply::withText(json_encode($reading, JSON_THROW_ON_ERROR));
        }
        $model = $this->turns->turn('Nauč se z téhle faktury ceník.', $replies);
        Turns::drainEvents();

        return ReceiptTurns::result($model);
    };
    $this->cards = fn () => CompanyContext::run($this->company->id, fn () => DB::table('proposals')
        ->where('payload->command->type', 'confirm_price_list_item')->get());
    $this->calls = fn () => CompanyContext::run($this->company->id, fn () => DB::table('model_calls')
        ->where('purpose', PricePhotoReader::PURPOSE)->get());
});

afterEach(fn () => Turns::repairInserts());

it('oddělí dvě podepisované karty, běžný metr čte model jako metre a původ přežije podpis', function () {
    $bytes = FileFixtures::png('faktura');
    $file = $this->turns->photo($bytes);
    $text = ($this->read)($file, ['is_document' => true, 'lines' => [
        $this->line, ['name' => 'Montáž', 'unit' => 'hour', 'unit_price' => 550],
    ]]);

    $cards = ($this->cards)();
    $items = collect(PriceList::all($this->company->id))->keyBy('name');
    expect($text)->toContain('Uložit do ceníku „Kotvení lišt“ za 40,50 Kč/m bez DPH, DPH 21 %?', '550 Kč/h', 'jestli své ceny')
        ->and($items)->toHaveCount(2)
        ->and($items['Kotvení lišt']->unit_price)->toBe(4050)
        ->and($items['Kotvení lišt']->unit->label())->toBe('m')
        ->and($items['Kotvení lišt']->state)->toBe(PriceListItemState::Unconfirmed)
        ->and($cards)->toHaveCount(2)
        ->and($cards->pluck('requires_signature')->all())->toBe([true, true]);

    $call = ($this->calls)()->sole();
    $image = json_decode($call->request, true)['messages'][0]['content'][0];
    expect($image['kind'])->toBe('image')
        ->and($image['ref'])->not->toBeEmpty()
        ->and($image['sha256'])->toBe(hash('sha256', $bytes))
        ->and($call->request)->not->toContain(base64_encode($bytes), 'base64');

    $card = $cards->first(fn ($row) => json_decode($row->payload, true)['command']['input']['item_id'] === $items['Kotvení lišt']->id);
    $signature = DeviceKey::registeredFor($this->scene->workerId)->sign(ProposalSignature::message($this->company->id, $card->id, $card->payload_hash, ['decision' => 'approve']));
    Proposals::answer($this->company, $this->scene->workerId, $card->id, ['decision' => 'approve'], new DeviceSignature($card->payload_hash, $signature));
    Turns::drainEvents();

    expect(PriceList::load($this->company, $items['Kotvení lišt']->id))->state->toBe(PriceListItemState::Confirmed)->origin->toBe(PriceListItemOrigin::Photo)
        ->and(PriceList::load($this->company, $items['Montáž']->id)->state)->toBe(PriceListItemState::Unconfirmed);
});

it('nečitelné nechá nepotvrzené, bez karty a bez náhradní ceny, opakování nevolá model', function () {
    $file = $this->turns->png('nabidka');
    $text = ($this->read)($file, ['is_document' => true, 'lines' => [
        $this->line, ['name' => 'Lak', 'unit' => 'litre', 'unit_price' => null],
        ['name' => null, 'unit' => null, 'unit_price' => 1.234],
    ]]);
    $again = ($this->read)($file);
    $lines = CompanyContext::run($this->company->id, fn () => json_decode(DB::table('price_list_photos')->value('lines'), true));

    expect($text)->toContain('Řádek 2', 'nečitelné', 'Zeptej se', 'Lak', 'Řádek 3')
        ->and($again)->toContain('už jsem četla', 'nečitelné')
        ->and($lines[1])->toMatchArray(['note' => 'nečitelné', 'state' => 'unconfirmed', 'unit_price' => null])
        ->and($lines[2]['unit_price'])->toBeNull()
        ->and(($this->calls)())->toHaveCount(1)
        ->and(($this->cards)())->toHaveCount(1);
    CompanyContext::run($this->company->id, function () {
        $kinds = app(RecordKinds::class);
        $actor = $this->scene->tradesman();
        $rows = collect($kinds->list($kinds->query('price_list'), $actor)->items);
        $row = $rows->firstWhere('title', 'Lak');
        expect($rows)->toHaveCount(3)->and($row->subtitle)->toBe('nečitelné')
            ->and($row->origin)->toBe('z fotky faktury')
            ->and($kinds->read($row->address->toString(), $actor))->toMatchArray(['state' => 'unconfirmed', 'note' => 'nečitelné', 'unit_price' => null]);
    });
    $other = Appointments::scene(phone: '602999888');
    expect(CompanyContext::run($other->company->id, fn () => DB::table('price_list_photos')->count()))->toBe(0);
});

it('jinou cenu jen řekne a položku nepřepíše', function () {
    PriceList::add($this->company, 'Kotvení lišt', 'metre', 3900, 'standard', actor: $this->scene->tradesman());
    $text = ($this->read)($this->turns->png('stara'), ['is_document' => true, 'lines' => [$this->line]]);

    expect($text)->toContain('rozdíl', '39 Kč/m', '40,50 Kč')
        ->and(($this->cards)())->toBeEmpty()
        ->and(PriceList::all($this->company->id)[0]->unit_price)->toBe(3900);
});

it('výstup mimo schéma s bm se neuloží ani částečně, po opravě model vrátí metre', function () {
    $file = $this->turns->png('metr');
    ($this->read)($file, ['is_document' => true, 'lines' => [$this->line, [...$this->line, 'unit' => 'bm']]]);
    expect(PriceList::all($this->company->id))->toBeEmpty()->and(($this->cards)())->toBeEmpty();

    ($this->read)($file, ['is_document' => true, 'lines' => [$this->line]]);
    expect(($this->cards)())->toHaveCount(1)->and(($this->calls)())->toHaveCount(2);
});

it('jiný dokument nevytvoří položky ani karty', function () {
    ($this->read)($this->turns->png('jina'), ['is_document' => false, 'lines' => [$this->line]]);
    expect(PriceList::all($this->company->id))->toBeEmpty()->and(($this->cards)())->toBeEmpty();
});

it('fotku před kontrolou nepošle modelu', function () {
    $file = $this->turns->photo(FileFixtures::png('ceka'), false);
    ($this->read)($file);
    expect(($this->calls)())->toBeEmpty()->and(($this->cards)())->toBeEmpty();
});

it('čistou fotku jiné firmy nepošle modelu', function () {
    $other = Appointments::scene(phone: '602999888');
    app(ConversationFiles::class)->append($other->tradesman(), (string) Str::uuid7(), FileFixtures::stream(FileFixtures::png('cizi')), null);
    $foreign = (string) CompanyContext::run($other->company->id, fn () => DB::table('files')->value('id'));
    app(Files::class)->recordScan(Actor::system($other->company->id), $foreign, ScanStatus::Clean);
    BlindFake::knows($foreign, 'test podvrženého ID mimo vlastní rozhovor');
    $model = $this->turns->turn('Přečti fakturu.', [Reply::withToolCall(ReadPriceListTool::NAME, ['file_id' => $foreign])]);
    expect(ReceiptTurns::result($model))->toContain('Fotku teď nejde otevřít');
    expect(($this->calls)())->toBeEmpty()->and(($this->cards)())->toBeEmpty();
});
