<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallbacks;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Tools\RefuseContact\RefuseContactTool;
use App\Domain\Company\Company;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Person;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * `refuse_contact` (#1038 část 2, zakladatel 12. 11. 2026: „Už v pilotu“, „Bára odpoví, zákaz trvá“): zákazník řekne
 * „nepište mi“ a Bára zákaz zapíše k člověku místnosti tahu; „zase pište“ ho zruší. Model o zákazu ví ze složky
 * (`contact_refused` v popisu místnosti). Zákazníkovi se zákazem se šablona předání ani „ověřím a ozvu se“ nedluží: neodejde, karta
 * řemeslníkovi zůstane a tah je vyřízený; odpověď na to, co napsal sám, odejde. Šev 3: tah s fake modelem nad
 * skutečným režimem zákazník a odchozími zprávami místnosti. Tah zapisuje vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

const REFUSE_PHONE = '+420777123456';

/** Tah, ve kterém model zavolá `refuse_contact` se vstupem `$input`; vrátí model s prompty. */
function refuseTurn(Company $company, string $room, array $input): FakeModel
{
    $model = FakeModel::swap([Reply::withToolCall(RefuseContactTool::NAME, $input, id: 'call_refuse'), Reply::withText('Rozumím.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room);

    return $model;
}

/** Text výsledku nástroje, který model dostal (bez poznámky o zbývajících voláních). */
function refuseResult(FakeModel $model): array
{
    $result = array_last($model->prompts()[1]->messages)->content[0];

    return ['text' => explode("\n\nV tomto tahu", $result->content)[0], 'error' => $result->isError];
}

/** Má člověk `$personId` zákaz kontaktu, jak je právě v databázi? */
function refusedNow(Company $company, string $personId): bool
{
    return CompanyContext::run($company->id, fn () => Person::query()->findOrFail($personId)->contact_refused);
}

function refuseRoomPerson(Company $company, string $room): string
{
    return (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room));
}

function refuseBefore(Company $company, string $room): void
{
    expect(CompanyActions::run($company, new SetContactRefusal(refuseRoomPerson($company, $room), true))->ok())->toBeTrue();
}

/** @return list<string|null> šablony odchozích zpráv místnosti; odpověď Báry šablonu nemá */
function refuseTemplates(Company $company, string $room): array
{
    return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('direction', MessageDirection::Outbound->value)
        ->orderBy('created_at')->orderBy('id')->pluck('template')->all());
}

it('„nepište mi“: zákaz se zapíše k člověku místnosti tahu, ne k člověku z argumentů, a Bára ví, co dál', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, REFUSE_PHONE, 'Už mi prosím nepište.')->roomId;
    $other = People::create($a, 'Jana Nováková', '+420602111222');
    // Argumenty člověka a místnosti test posílá schválně: nástroj je ignoruje, platí místnost tahu.
    BlindFake::knows($other, 'schválně jiný člověk v argumentu: test hlídá, že zákaz jde k člověku místnosti tahu');
    BlindFake::knows($room, 'místnost v argumentu, kterou nástroj schválně ignoruje: platí místnost tahu');

    $model = refuseTurn($a, $room, ['refused' => true, 'person_id' => $other, 'room_id' => $room]);

    expect(refuseResult($model))->toBe(['text' => RefuseContactTool::REFUSED, 'error' => false])
        ->and(refusedNow($a, refuseRoomPerson($a, $room)))->toBeTrue()
        ->and(refusedNow($a, $other))->toBeFalse()
        ->and(Turns::steps($a))->toContain('gate_decision:execute');
});

it('„zase mi pište“: zákaz se zruší', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, REFUSE_PHONE, 'Klidně mi zase pište.')->roomId;
    refuseBefore($a, $room);

    $model = refuseTurn($a, $room, ['refused' => false]);

    expect(refuseResult($model))->toBe(['text' => RefuseContactTool::RESUMED, 'error' => false])
        ->and(refusedNow($a, refuseRoomPerson($a, $room)))->toBeFalse();
});

it('místnost bez člověka: nic se nezapíše a Bára se to dozví', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, null, 'Nepište mi.')->roomId;

    $model = refuseTurn($a, $room, ['refused' => true]);

    expect(refuseResult($model))->toBe(['text' => RefuseContactTool::NO_CUSTOMER, 'error' => true])
        ->and(CompanyContext::run($a->id, fn () => Person::query()->where('contact_refused', true)->count()))->toBe(0);
});

it('model o zákazu ví z popisu místnosti tahu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $before = refuseTurn($a, $room, ['refused' => true])->prompts()[0]->system;
    Rooms::sms($a, REFUSE_PHONE, 'A ještě jedna věc, máte i baterie do sprchy?');
    $model = FakeModel::swap([Reply::withText('Ano.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect($before)->toContain('"contact_refused": false')
        ->and($model->prompts()[0]->system)->toContain('"contact_refused": true');
});

it('zákazník se zákazem napíše sám: odpověď na jeho zprávu odejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    refuseBefore($a, $room);
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Pošlete mi prosím fotku baterie.'])
        ->and(array_column(Turns::all($a), 'state'))->toBe(['done']);
});

it('předání u zákazníka se zákazem: šablona předání neodejde, řemeslník otázku má s customer_notified false a tah je vyřízený', function () {
    $a = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($a);
    refuseBefore($a, $room);
    $model = FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 2000, 'quote_id' => null]]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($a, $room);

    expect(refuseTemplates($a, $room))->toBe([])
        ->and(Turns::handoffs($a))->toHaveCount(1)
        ->and(Turns::handoffs($a)[0]['payload']['customer_notified'])->toBeFalse()
        ->and($model->remaining())->toBe(1)
        ->and(array_column(Turns::all($a), 'state'))->toBe(['done']);
});

it('odpověď s cenou čeká na kartě: „ověřím a ozvu se“ neodejde, karta zůstane a předání nevznikne', function () {
    GrantedAreas::install(false);
    $a = Companies::create('Hájek podlahy');
    $item = PriceList::confirmedItem($a);
    $room = (string) Rooms::sms($a, REFUSE_PHONE, 'Kolik stojí vinyl na 12 m²?')->roomId;
    refuseBefore($a, $room);
    FakeModel::swap([ReplyTurns::call('Pokládka vinylu na 12 m² vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]], 'call_price'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);

    expect(refuseTemplates($a, $room))->toBe([])
        ->and(array_column(FollowUpTurns::cards($a), 'status'))->toBe(['pending'])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(array_column(Turns::all($a), 'state'))->toBe(['done']);
});

it('„mluvím jen já“ a zákaz: odpověď jde na kartu, šablona předání neodejde, tah je vyřízený bez předání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    Outbound::silent($a, refuseRoomPerson($a, $room));
    refuseBefore($a, $room);
    FakeModel::swap([ReplyTurns::call('Pošlete mi prosím fotku baterie.'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);

    expect(refuseTemplates($a, $room))->toBe([])
        ->and(FollowUpTurns::cards($a))->toHaveCount(1)
        ->and(Turns::handoffs($a))->toBe([])
        ->and(array_column(Turns::all($a), 'state'))->toBe(['done']);
});

it('tah bez odpovědi u zákazníka se zákazem: záloha šablonu nepošle, řemeslník předání dostane s customer_notified false', function () {
    $a = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($a);
    refuseBefore($a, $room);
    FakeModel::swap([Reply::withText('Nevím.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect(refuseTemplates($a, $room))->toBe([])
        ->and(Turns::handoffs($a))->toHaveCount(1)
        ->and(Turns::handoffs($a)[0]['payload']['customer_notified'])->toBeFalse();
});

it('bez zákazu odejde šablona předání jako dřív (kontrola, že test výše zkouší zákaz)', function () {
    $a = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($a);
    FakeModel::swap([Reply::withText('Nevím.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect(refuseTemplates($a, $room))->toBe([HandoffTemplate::NAME])
        ->and(Turns::handoffs($a)[0]['payload']['customer_notified'])->toBeTrue();
});

it('každá šablona zálohy má původ šablony předání, takže `notifiesCustomer()` se smí ptát na šablonu předání', function () {
    $templates = app(MessageTemplates::class);
    $origin = fn (string $template) => $templates->get($template)->turnOrigin()?->value;
    $fallbacks = array_map(fn (FallbackReason $reason) => $origin(app(TurnFallbacks::class)->of($reason)->customerTemplate()), FallbackReason::cases());

    expect(array_values(array_unique($fallbacks)))->toBe([$origin(HandoffTemplate::NAME)])
        ->and($origin(HandoffTemplate::NAME))->not->toBeNull();
});
