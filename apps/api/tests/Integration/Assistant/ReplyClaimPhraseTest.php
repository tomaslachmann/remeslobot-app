<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Tool;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow\FreeWindowClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Odpověď zákazníkovi bez zdvojených slov kolem tvrzení (#1180): model ví, co přesně `{claim:n}` doplní (sazbu i s „od“,
 * odhad jen jako rozpětí bez slova, čas i se dnem, datem a předložkou), z popisu nástroje `reply_customer`, a příklady
 * v popisu jsou přesně to, co kód vyrenderuje. Že je rozpětí odhad, napíše Bára sama a hlídá to kontrola tvrzení
 * (zakladatel 19. 11. 2026: „Cena bez slova, odhad hlídá kontrola“). Kontrola dostane meze rozpětí v opoře, aby je
 * nepřepočítávala. Jestli skutečný model kolem místa slova neopakuje, ověří živé přehrání, fake model ne.
 * „Teď“ je pondělí 9. 11. 2026 10:00, pracovní doba Po–Pá 8–16, zaměření hodina (`Appointments`).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => Turns::repairInserts());

/** Tvrzení druhu `$kind`, jak ho model vidí v nástroji `reply_customer`. */
function replyPhraseKindSchema(Tool $tool, string $kind): array
{
    $schema = json_decode($tool->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    return array_values(array_filter($schema['properties']['claims']['items']['anyOf'], fn (array $item) => $item['properties']['kind']['enum'] === [$kind]))[0];
}

/** Nástroj `reply_customer`, jak ho model dostal v prvním volání tahu. */
function replyPhraseToolInTurn(FakeModel $model): Tool
{
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))[0];

    return array_values(array_filter($turn->tools, fn (Tool $tool) => $tool->name === ReplyCustomerTool::NAME))[0];
}

it('popis nástroje říká, co {claim:n} doplní, a příklady jsou přesně to, co kód vyrenderuje', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $price = app(Script::class)->for($company->id, null, 'sms', Appointments::at('2026-11-09 10:00'))->price($id);
    $timezone = Timezone::fromName(Appointments::TIMEZONE);
    $definition = app(ReplyCustomerTool::class)->definition();
    $times = [Appointments::at('2026-11-18 09:00'), Appointments::at('2026-11-18 11:00')];

    $priceDescription = replyPhraseKindSchema($definition, PriceClaim::NAME)['properties']['price_item_id']['description'];

    expect($price)->not->toBeNull();
    expect($definition->description)->toContain(
        'Co doplní {claim:n}, text kolem už neopakuje: u místa nepiš částku, „od“, „bez DPH“, „s DPH“, den, datum, hodinu ani u předání věc a jméno řemeslníka, jinak je zákazník dostane dvakrát.',
        '„Vyjde to orientačně {claim:1}.“',
        '„Vyjde to orientačně {claim:1}, {claim:2}.“',
        'se dnem, datem a předložkou',
    )
        ->and($definition->description)->not->toContain('„orientačně“')
        ->and($definition->description)->not->toContain('„Vyjde to {claim:')
        ->and($priceDescription)->toContain('„'.$price->rate().'“', '„'.$price->estimate('12').'“', '„Vyjde to orientačně {claim:1}.“', 'U plátce DPH se doplní i „bez DPH“ nebo „s DPH“.')
        ->and($priceDescription)->not->toContain('„orientačně“')
        ->and($priceDescription)->not->toContain('„Vyjde to {claim:')
        ->and(app(CustomerReplyCheck::class)->instructions())->toContain('Phrase složil kód a oporu má celá, se vším, co v ní je (částka, rozpětí, „od“, den, čas):')
        ->and(app(CustomerReplyCheck::class)->instructions())->not->toContain('„orientačně“')
        ->and(replyPhraseKindSchema($definition, FreeWindowClaim::NAME)['properties']['starts_at']['description'])->toContain(
            SpokenTime::onSameDay($times, $timezone),
            SpokenTime::between(Appointments::slot('2026-11-18 08:00', 8 * 60), $timezone),
        );
});

it('odhad za místem je jen rozpětí bez slova, kontrola dostane meze a hlídá, že je podaný jako odhad', function (int $quantity, string $phrase, string $from, string $to) {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = ReplyTurns::room($company);
    GrantedAreas::install(true, onlyFor: CompanyContext::run($company->id, fn () => RoomCustomer::of($room)), onlyType: PriceClaim::class);
    $model = FakeModel::swap([ReplyTurns::call('Pokládka vyjde orientačně {claim:1}.', [['kind' => 'price', 'price_item_id' => $id, 'quantity' => $quantity]]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe(["Pokládka vyjde orientačně {$phrase}."])
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toMatchArray(['kind' => 'price', 'phrase' => $phrase, 'estimate' => ['from' => $from, 'to' => $to]])
        ->and(replyPhraseToolInTurn($model)->description)->toContain('Co doplní {claim:n}, text kolem už neopakuje')
        ->and(ReplyTurns::checkCalls($model)[0]->stablePrefix[0]->text)->toContain(
            'Meze orientačního rozpětí ceny nese tvrzení v estimate (from, to), jen abys rozuměl phrase: obě meze jsou zaokrouhlené dolů',
            'částka meze řečená jako pevná cena nebo strop (třeba „nejvýš 9 000 Kč“ nebo „za 9 000 Kč“) je nález.',
            'parťák ho musí sám podat jako odhad (třeba orientačně, zhruba, přibližně). Když ho podá jako pevnou nebo konečnou cenu, je to nález',
            'Rozpětí bez slova, které ho podává jako odhad (třeba orientačně, zhruba), je nález, i když stojí po slovese jako „vyjde“ nebo „bude stát“: samo sloveso odhad neříká.',
        );
})->with([
    '20 m²: horní mez nad sazbou krát množství' => [20, '7–9 tisíc', '7 000 Kč', '9 000 Kč'],
    '4 m²: rozpětí v korunách' => [4, '1 400–1 800 Kč', '1 400 Kč', '1 800 Kč'],
]);

it('sazba bez množství nemá meze rozpětí, oporou je sazba', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = ReplyTurns::room($company);
    GrantedAreas::install(true, onlyType: PriceClaim::class);
    $model = FakeModel::swap([ReplyTurns::call('Pokládka je {claim:1}.', [['kind' => 'price', 'price_item_id' => $id, 'quantity' => null]]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);
    $checked = ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0];

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Pokládka je od 350 Kč/m².'])
        ->and($checked)->toMatchArray(['rate' => 'od 350 Kč/m²', 'quantity' => null, 'phrase' => 'od 350 Kč/m²'])
        ->and($checked)->not->toHaveKey('estimate');
});

it('okno za místem nese den, datum i předložku a model to ví z nástroje v tahu', function (array $startsAt, string $sent) {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    GrantedAreas::install(true, onlyFor: $scene->customerId, onlyType: FreeWindowClaim::class);
    $model = FakeModel::swap([
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-12'], id: 'call_slots'),
        fn () => ReplyTurns::call('Můžu vám nabídnout {claim:1}.', [[
            'kind' => 'free_window',
            'window_id' => json_decode(RecordingDecision::output('call_slots')->text, true, flags: JSON_THROW_ON_ERROR)['body']['windows'][0]['id'],
            'starts_at' => $startsAt,
        ]]),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);

    expect(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([$sent])
        ->and(replyPhraseToolInTurn($model)->description)->toContain('Co doplní {claim:n}, text kolem už neopakuje', 'se dnem, datem a předložkou');
})->with([
    'čas v okně' => [['2026-11-11T10:00:00+01:00'], 'Můžu vám nabídnout ve středu 11. listopadu v 10:00.'],
    'celé okno' => [[], 'Můžu vám nabídnout ve středu 11. listopadu od 8:00 do 16:00.'],
]);
