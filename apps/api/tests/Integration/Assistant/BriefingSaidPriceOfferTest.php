<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Context\Dossier\Observations\SaidPrices\SaidPrices;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\ChangePriceListItemPrice\ChangePriceListItemPriceTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Proposals\Commands\ChangePriceListItemPrice\ChangePriceListItemPriceCommand;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\BriefingTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Documents\SaidLines;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Porada: nabídka změny ceníku z opakované řečené ceny (#1224; zakladatel 25. 11. 2026: „Ano, po faktuře z věty“, a „pozorování
 * má patřit k myšlení“). Šev 3 s fake modelem nad večerní poradou: postřeh `said_prices` ve složce firmy → karta „Změnit
 * v ceníku?“ existujícím nástrojem, nic se nezapíše do souhlasu.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | tři faktury s cenou 380 Kč/m² u položky za 350 Kč/m², večerní porada | ve složce firmy tři řádky `said_prices` se stejnou položkou a cenami |
 * | model z nich zavolá `change_price_list_item_price` | karta „Změnit v ceníku?“ s podpisem v rozhovoru vlastníka, cena v ceníku zůstává 350 Kč, zákazníkovi nic |
 *
 * Že model nabídne jen při opakované stejné ceně a jen jednou, říká pokyn porady; jeho kvalitu měří eval (TODO(#746)).
 * „Teď“ je pondělí 9. 11. 2026 18:00, čas večerní porady.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 18:00'));
    Turns::startAt(Appointments::at('2026-11-09 18:00'));
    Proposals::registerTestModules();
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
    PriceList::acceptSignatures();
    $this->scene = Appointments::scene();
});

afterEach(fn () => Turns::repairInserts());

/**
 * Řádky postřehu „řečená cena“ ze složky, kterou model v poradě dostal.
 *
 * @return list<array<string, mixed>>
 */
function briefingSaidPrices(Prompt $prompt): array
{
    foreach (explode("\n", $prompt->system) as $line) {
        $data = json_decode($line, true);
        if (is_array($data) && isset($data['observations'])) {
            return $data['observations'][SaidPrices::NAME] ?? [];
        }
    }

    return [];
}

it('po třech fakturách s cenou jinou než ceník večerní porada nabídne změnu ceníku kartou; cena se do souhlasu nemění', function () {
    $item = PriceList::confirmedItem($this->scene->company, 'Pokládka vinylu', 35000, $this->scene->tradesman());
    foreach (range(1, 3) as $ignored) {
        SaidLines::draft($this->scene->company, $item, $this->scene->jobId);
    }
    Turns::drainEvents();
    BlindFake::knows($item, 'položka ceníku z přípravy testu; Hlídač by ji dohledal přes search_records, test ten krok vynechává');
    $model = FakeModel::swap([
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Dnes je všechno vyřízené.'], id: 'call_closing'),
        fn (Prompt $prompt) => Reply::withToolCall(ChangePriceListItemPriceTool::NAME, [
            'price_list_item_id' => briefingSaidPrices($prompt)[0]['item'], 'unit_price' => 380,
        ], id: 'call_change'),
        Reply::withText('Hotovo.'),
    ]);

    BriefingTurns::start($this->scene->company, 'evening');
    BriefingTurns::run($this->scene->company);

    $rows = briefingSaidPrices($model->prompts()[0]);
    [, $error] = ReplyTurns::results($model)[1];
    $cards = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [ChangePriceListItemPriceCommand::NAME])->get()->all());
    $prices = array_map(fn ($listed) => $listed->unit_price, PriceList::all($this->scene->company->id));

    expect($rows)->toHaveCount(3)
        ->and(array_unique(array_column($rows, 'item')))->toBe(["price_list/{$item}"])
        ->and(array_unique(array_column($rows, 'said')))->toBe(['380 Kč/m²'])
        ->and(array_unique(array_column($rows, 'listed')))->toBe(['350 Kč/m²'])
        ->and($error)->toBeFalse()
        ->and($cards)->toHaveCount(1)
        ->and([$cards[0]->status, (bool) $cards[0]->requires_signature, $cards[0]->subject_id])->toBe(['pending', true, $this->scene->workerId])
        ->and(json_decode($cards[0]->payload, true)['command']['input'])->toMatchArray(['item_id' => $item, 'unit_price' => 38000, 'origin' => 'conversation'])
        ->and($prices)->toBe([35000])
        ->and(RecordingOutbound::$sent)->toBe([]);
});
