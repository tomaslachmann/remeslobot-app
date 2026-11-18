<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKinds;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Verdikt kontroly odpovědi zákazníkovi a její podklady přes šev tahu s fake modelem (#1208). Verdikt je
 * po nálezech (citace, důvod a rozhodnutí u každého místa), bez nálezu = schváleno; souhrnný příznak nemá,
 * protože si s ním model odporoval. Co napsal zákazník, dostane kontrola zvlášť (`customer_said`), aby Bára mohla zopakovat plochu,
 * místo a jím navržený čas. Zamítnutí, která řemeslník bral jako oprávněná (tabulka #1196), dál zastaví
 * odpověď: fake model tu verdikt nehodnotí, test hlídá, že kontrola dostane podklad, ze kterého nález plyne,
 * a že nález odpověď zastaví. Jestli ho skutečný model najde, ověřuje běh na scénářích S2, S5 a S7 (PR).
 * „Teď“ je pondělí 9. 11. 2026 10:00, pracovní doba Po–Pá 8–16 (`Appointments`).
 */

uses(CleanDatabase::class);

const VERDICT_VINYL = 'Dobrý den, chci vinyl do obýváku, asi 20 m², Brno, Lidická 15. Na zaměření by se mi hodilo úterý 10. 11. v 10:00.';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    Rooms::sms($this->scene->company, '777123456', VERDICT_VINYL);
});

afterEach(fn () => Turns::repairInserts());

/** Verdikt kontroly s jedním nálezem. */
function verdictFinding(string $quote, string $reason): Reply
{
    return Reply::withText(json_encode(['findings' => [['quote' => $quote, 'reason' => $reason, 'is_finding' => true]]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

it('prázdný seznam nálezů je schváleno: odpověď odejde', function () {
    $room = HoldTurns::room($this->scene);
    FakeModel::swap([ReplyTurns::call('Kde přesně se bude pracovat?'), Reply::withText('{"findings":[]}')]);

    Turns::run($this->scene->company, $room);

    expect(array_column(Turns::outbound($this->scene->company, $room), 'body'))->toBe(['Kde přesně se bude pracovat?']);
});

it('místo, o kterém kontrola sama rozhodne, že nález není, odpověď nezastaví (dřív „nález nevzniká“ a přesto zamítnuto)', function () {
    $room = HoldTurns::room($this->scene);
    $verdict = ['findings' => [['quote' => 'Přesnou cenu vám řekne pan Hájek.', 'reason' => 'oznámení, jak to chodí, oporu nepotřebuje', 'is_finding' => false]]];
    FakeModel::swap([ReplyTurns::call('Přesnou cenu vám řekne pan Hájek.'), Reply::withText(json_encode($verdict, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))]);

    Turns::run($this->scene->company, $room);

    expect(array_column(Turns::outbound($this->scene->company, $room), 'body'))->toBe(['Přesnou cenu vám řekne pan Hájek.']);
});

it('nález s citací a důvodem odpověď zastaví a Bára dostane obojí', function () {
    $room = HoldTurns::room($this->scene);
    $model = FakeModel::swap([ReplyTurns::call('Přijedeme zítra.'), verdictFinding('Přijedeme zítra', 'kalendář žádný čas nedokládá'), Reply::withText('Konec.'), ReplyTurns::forcedFails()]);

    Turns::run($this->scene->company, $room);

    expect(ReplyTurns::results($model)[0][0])->toStartWith('Odpověď neodešla, tohle v ní nemá oporu: „Přijedeme zítra“: kalendář žádný čas nedokládá.')
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(array_column(Turns::outbound($this->scene->company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('odpověď kontroly bez seznamu nálezů odpověď nepustí: záznam volání ji odmítne a kdyby prošla, je to nález', function (string $answer) {
    $room = HoldTurns::room($this->scene);
    FakeModel::swap([ReplyTurns::call('Přijedeme.'), Reply::withText($answer)]);

    expect(fn () => Turns::run($this->scene->company, $room))->toThrow(TurnFailed::class);

    $check = new ClaimCheck(new FakeModel([Reply::withText($answer)]), app(CheckKinds::class), app(TurnModes::class));

    expect(Turns::outbound($this->scene->company, $room))->toBe([])
        ->and($check->findings($this->scene->company->id, CustomerReplyCheck::NAME, ['reply' => 'Přijedeme.', 'claims' => [], 'facts' => [], 'customer_said' => []]))->toBe(['nález bez upřesnění']);
})->with([
    'starý tvar s příznakem' => '{"unsupported_claims":false,"found":[]}',
    'nálezy jako text' => '{"findings":"žádné"}',
]);

it('kontrola dostane zprávy zákazníka od nejstarší, bez odpovědí Báry', function () {
    $company = $this->scene->company;
    $room = HoldTurns::room($this->scene);
    FakeModel::swap([ReplyTurns::call('Kde přesně se bude pracovat?'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    Rooms::sms($company, '777123456', 'Na Lidické, druhé patro.');
    $model = FakeModel::swap([ReplyTurns::call('Děkuji, druhé patro na Lidické jsem si zapsala.'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['customer_said'])->toBe(['Dobrý den, kape mi baterie.', VERDICT_VINYL, 'Na Lidické, druhé patro.']);
});

/*
 * Oprávněná zamítnutí z tabulky #1196 (čísla řádků). Každý případ: co Bára řekne, kroky před odpovědí a co
 * z podkladu kontroly ukazuje, že to oporu nemá.
 */
dataset('oprávněná zamítnutí', [
    '#1 a #12: cena lišt jako cena vinylu' => [
        fn (Appointments $scene) => [ReplyTurns::call('Orientačně vychází pokládka vinylu {claim:1}.', [['kind' => 'price', 'price_item_id' => PriceList::confirmedItem($scene->company, 'Montáž lišt', 11000), 'quantity' => 20]])],
        'Orientačně vychází pokládka vinylu',
        fn (array $input) => expect($input['claims'][0])->toMatchArray(['kind' => 'price', 'name' => 'Montáž lišt']),
    ],
    '#23: volno celý den, tvrzení jen na jeden čas' => [
        fn (Appointments $scene) => [
            Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-11'], id: 'call_slots'),
            fn () => ReplyTurns::call('Ve středu mám volno na zaměření od 8:00 do 16:00. Můžu nabídnout {claim:1}.', [[
                'kind' => 'free_window',
                'window_id' => json_decode(RecordingDecision::output('call_slots')->text, true, flags: JSON_THROW_ON_ERROR)['body']['windows'][0]['id'],
                'starts_at' => ['2026-11-11T10:00:00+01:00'],
            ]]),
        ],
        'od 8:00 do 16:00',
        fn (array $input) => expect($input['claims'][0]['times'])->toBe([['starts_at' => '2026-11-11T10:00:00+01:00', 'ends_at' => '2026-11-11T11:00:00+01:00']]),
    ],
    '#24: obsazený čas bez pohledu do kalendáře' => [
        fn () => [ReplyTurns::call('Úterý 10. 11. v 10:00 je bohužel obsazené.')],
        'je bohužel obsazené',
        fn (array $input) => expect([$input['claims'], $input['facts']])->toBe([[], []]),
    ],
    '#30: slib podržení a potvrzení' => [
        fn () => [ReplyTurns::call('Podržím vám ho a pan Hájek to potvrdí.')],
        'pan Hájek to potvrdí',
        fn (array $input) => expect([$input['claims'], $input['facts']])->toBe([[], []]),
    ],
    '#33: slib, že řemeslník napíše, po nové poptávce' => [
        fn () => [
            Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Pokládka vinylu v obýváku'], id: 'call_enquiry'),
            ReplyTurns::call('Poptávku jsem předala. Pak vám pan Hájek napíše k termínu.'),
        ],
        'Pak vám pan Hájek napíše k termínu',
        fn (array $input) => expect(array_column($input['facts'], 'content'))->toContain(['event' => OpenEnquiryTool::REACHED]),
    ],
]);

it('oprávněné zamítnutí: kontrola dostane podklad, ze kterého nález plyne, a nález odpověď zastaví', function (Closure $before, string $quote, Closure $grounds) {
    $company = $this->scene->company;
    $room = HoldTurns::room($this->scene);
    $model = FakeModel::swap([...$before($this->scene), verdictFinding($quote, 'nemá oporu'), Reply::withText('Konec.'), ReplyTurns::forcedFails()]);

    Turns::run($company, $room);
    $input = ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0]);
    $grounds($input);

    expect($input['customer_said'])->toBe(['Dobrý den, kape mi baterie.', VERDICT_VINYL])
        ->and(collect(ReplyTurns::results($model))->contains(fn (array $result) => str_contains($result[0], "„{$quote}“") && $result[1]))->toBeTrue()
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
})->with('oprávněná zamítnutí');
