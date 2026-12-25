<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Risk\GrantedAreas;

/*
 * Odpověď řemeslníka, kterou kontrola zastavila, jde k němu na kartu (#2380; zakladatel 24. 12. 2026: „Zpráva jde ke mně na
 * kartu (Doporučeno)“). Přes šev navazujícího tahu s fake modelem:
 *
 * | Situace | Co se stane |
 * |---|---|
 * | druhý nález v navazujícím tahu, odpověď by jinak odešla sama | nic neodejde, čeká jedna karta se zněním a označeným místem, nové předání nevznikne |
 * | totéž s povolenými cenami („proveď a oznam“) | stejně: jedna karta, žádné oznámení o odeslání |
 * | totéž u slevy, která jde na kartu vždy | jedna karta, jen její věta řekne, čím si Bára není jistá |
 * | kontrola místo neopsala doslova | karta ho neukáže, jen řekne, že si není vším jistá |
 * | cena nebo sleva, kontrola a její opakování se rozejdou (#2381) | platí nález: po druhém pokusu jedna karta |
 * | „Ano“ | zákazník dostane přesně to znění, jednou |
 * | „Ne“ | zákazník to znění nedostane |
 * | obnovený tah po založení karty | karta zůstane jedna, kontrola se nevolá a nic neodejde |
 * | první nález | Bára má další pokus jako dřív |
 * | běžný tah zákazníka | beze změny: předání, žádná karta |
 */

uses(CleanDatabase::class);

const STOPPED_TEXT = 'Přijede v úterý.';

const STOPPED_CARD = 'Komu: Jana Nováková, +420 602 111 222. Napsala bych takhle, jen si nejsem jistá tímhle: „v úterý“. Můžu to i tak poslat?';

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
    People::create($this->scene->company, 'Jana Nováková', '+420602111222');
    $this->room = FollowUpTurns::room($this->scene->company);
});

afterEach(fn () => Turns::repairInserts());

/** Řemeslník odpověděl `$said` a kontrola zastavila oba pokusy předat to textem `$text` (`$disputed`: její opakování nález pokaždé nepotvrdilo); vrátí model navazujícího tahu. @param list<array<string, mixed>> $claims */
function stoppedRelay(object $test, string $said = FollowUpTurns::PLAIN, string $text = STOPPED_TEXT, array $claims = [], string $quote = 'v úterý', bool $disputed = false): FakeModel
{
    if ($disputed) {
        BlindFake::scriptedRepeats();
    }
    $finds = [ReplyTurns::checkFinds($quote), ...($disputed ? [ReplyTurns::checkPasses()] : [])];
    FollowUpTurns::close($test->scene, FollowUpTurns::handoff($test->scene->company, $test->room), $said);

    return FollowUpTurns::run(FollowUpTurns::job(), [
        ReplyTurns::call($text, $claims), ...$finds,
        ReplyTurns::call($text, $claims, 'call_retry'), ...$finds,
        Reply::withText('Tohle se už nezavolá.'),
    ]);
}

/** @return array{text: string, body: string} věta jediné karty a znění, které po schválení odejde */
function stoppedCard(object $test): array
{
    $cards = FollowUpTurns::cards($test->scene->company);
    expect($cards)->toHaveCount(1)->and($cards[0]->status)->toBe('pending');
    $payload = json_decode($cards[0]->payload, true, flags: JSON_THROW_ON_ERROR);

    return ['text' => $payload['text'], 'body' => $payload['command']['input']['reply']['text']];
}

it('druhý nález: nic neodejde, čeká karta se zněním a označeným místem a nové předání nevznikne', function () {
    $model = stoppedRelay($this);

    expect(stoppedCard($this))->toBe(['text' => STOPPED_CARD, 'body' => STOPPED_TEXT])
        ->and(FollowUpTurns::outbound($this->scene->company, $this->room))->toBe([ReplyTurns::HANDOFF_TEXT])
        // Jen předání, na které už odpověděl.
        ->and(Turns::handoffs($this->scene->company))->toHaveCount(1)
        ->and(CardAnswers::notices($this->scene->company))->toBe([])
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(2)
        ->and($model->remaining())->toBe(1)
        ->and(FollowUpTurns::turns($this->scene->company)[0]->state)->toBe('done');
});

it('s povolenými cenami vznikne táž jedna karta a oznámení, že odpověď odešla, ne', function () {
    $price = PriceList::replyClaim($this->scene->company, $this->scene->tradesman());
    GrantedAreas::install(true);

    stoppedRelay($this, text: 'Pokládka vyjde {claim:1}, přijede v úterý.', claims: [$price]);

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:execute_and_notify')
        ->and(stoppedCard($this))->toBe(['text' => STOPPED_CARD, 'body' => 'Pokládka vyjde 4–5 tisíc, přijede v úterý.'])
        ->and(CardAnswers::notices($this->scene->company))->toBe([])
        ->and(FollowUpTurns::outbound($this->scene->company, $this->room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($this->scene->company))->toHaveCount(1);
});

it('sleva, která jde na kartu vždy: jedna karta, jen její věta řekne, čím si Bára není jistá', function () {
    stoppedRelay($this, FollowUpTurns::DISCOUNT, 'Slevu vám dá, přijede v úterý.', [['kind' => 'relayed_discount']]);

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:propose')
        ->and(stoppedCard($this))->toBe(['text' => STOPPED_CARD, 'body' => 'Slevu vám dá, přijede v úterý.'])
        ->and(Turns::handoffs($this->scene->company))->toHaveCount(1);
});

it('cena nebo sleva, u které opakování kontroly nález nepotvrdí: neodejde sama, čeká karta (#2381)', function (bool $discount, string $body) {
    $claim = $discount ? ['kind' => 'relayed_discount'] : PriceList::replyClaim($this->scene->company, $this->scene->tradesman());
    GrantedAreas::install(true);

    $model = stoppedRelay($this, $discount ? FollowUpTurns::DISCOUNT : FollowUpTurns::PLAIN, $discount ? $body : 'Pokládka vyjde {claim:1}, přijede v úterý.', [$claim], disputed: true);

    expect(stoppedCard($this))->toBe(['text' => STOPPED_CARD, 'body' => $body])
        ->and(FollowUpTurns::outbound($this->scene->company, $this->room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and($model->remaining())->toBe(1);
})->with([
    'cena' => [false, 'Pokládka vyjde 4–5 tisíc, přijede v úterý.'],
    'sleva' => [true, 'Slevu vám dá, přijede v úterý.'],
]);

it('místo, které ve zprávě doslova není, karta neukáže a řekne jen, že si Bára není vším jistá', function () {
    stoppedRelay($this, quote: 've středu');

    expect(stoppedCard($this)['text'])->toBe('Komu: Jana Nováková, +420 602 111 222. Napsala bych takhle, jen si v tom nejsem vším jistá. Můžu to i tak poslat?');
});

it('jeho „ano“ pošle zákazníkovi přesně to znění, jednou', function () {
    stoppedRelay($this);

    CardAnswers::answer($this->scene, FollowUpTurns::cards($this->scene->company)[0]->id, ['decision' => 'approve']);
    Turns::drainEvents();

    expect(FollowUpTurns::outbound($this->scene->company, $this->room))->toBe([ReplyTurns::HANDOFF_TEXT, STOPPED_TEXT]);
});

it('jeho „ne“: zákazník to znění nedostane a nic dalšího nečeká', function () {
    stoppedRelay($this);

    CardAnswers::answer($this->scene, FollowUpTurns::cards($this->scene->company)[0]->id, ['decision' => 'decline']);

    expect(FollowUpTurns::outbound($this->scene->company, $this->room))->not->toContain(STOPPED_TEXT)
        ->and(array_column(FollowUpTurns::cards($this->scene->company), 'status'))->not->toContain('pending')
        ->and(Turns::handoffs($this->scene->company))->toHaveCount(1);
});

it('tah spadne po založení karty a obnoví se: karta zůstane jedna, kontrola se nevolá a nic neodejde', function () {
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($this->scene->company, $this->room), FollowUpTurns::PLAIN);
    $job = FollowUpTurns::job();
    $crash = function (): Reply {
        Turns::breakInserts('assistant_turn_steps', 'tool_result');

        return ReplyTurns::checkFinds('v úterý');
    };

    expect(fn () => FollowUpTurns::run($job, [ReplyTurns::call(STOPPED_TEXT), ReplyTurns::checkFinds('v úterý'), ReplyTurns::call(STOPPED_TEXT, id: 'call_retry'), $crash]))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    // Podruhé by kontrola prošla a zpráva by odešla vedle karty.
    $model = FollowUpTurns::run($job, [ReplyTurns::checkPasses()]);

    expect($model->prompts())->toBe([])
        ->and(stoppedCard($this))->toBe(['text' => STOPPED_CARD, 'body' => STOPPED_TEXT])
        ->and(FollowUpTurns::outbound($this->scene->company, $this->room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($this->scene->company))->toHaveCount(1)
        ->and(FollowUpTurns::turns($this->scene->company)[0]->state)->toBe('done');
});

it('po prvním nálezu má Bára další pokus: opravená odpověď odejde bez karty', function () {
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($this->scene->company, $this->room), FollowUpTurns::PLAIN);

    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(STOPPED_TEXT), ReplyTurns::checkFinds('v úterý'), ReplyTurns::call('Projde si to a ozve se.', id: 'call_retry'), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($this->scene->company, $this->room))->toBe([ReplyTurns::HANDOFF_TEXT, 'Projde si to a ozve se.'])
        ->and(FollowUpTurns::cards($this->scene->company))->toBe([]);
});

it('v běžném tahu zákazníka se nic nemění: po druhém nálezu dostane řemeslník předání, ne kartu', function () {
    FakeModel::swap([ReplyTurns::call(STOPPED_TEXT), ReplyTurns::checkFinds('v úterý'), ReplyTurns::call(STOPPED_TEXT, id: 'call_retry'), ReplyTurns::checkFinds('v úterý')]);

    Turns::run($this->scene->company, $this->room);

    expect(FollowUpTurns::cards($this->scene->company))->toBe([])
        ->and(Turns::handoffs($this->scene->company))->toHaveCount(1)
        ->and(FollowUpTurns::outbound($this->scene->company, $this->room))->toBe([ReplyTurns::HANDOFF_TEXT]);
});
