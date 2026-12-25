<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Events\CueSubject;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversation\CustomerReplyCards;
use Tests\Support\Outbound;
use Tests\Support\Proposals;

/*
 * Po „ne“ na kartě zprávy zákazníkovi ví Bára dvě věci (#1819, zakladatel 25. 12. 2026): zpráva neodešla a zákazník na ni
 * čeká, nebo nečeká. Tah řemeslníka i Hlídač je mají z téhož výtahu karty (`CardOutcomes`).
 *
 * | Karta | `message.status` | `customer_waiting` |
 * |---|---|---|
 * | odpověď zákazníkovi, řemeslník ji nechce a nic jiného neodešlo | not_sent | true |
 * | totéž, zákazníkovi pak nějaká zpráva odešla | not_sent | false |
 * | schválená odpověď, kterou řemeslník vrátil | undone | true |
 * | odpověď, která odešla nebo odchází | queued | chybí |
 * | zpráva, kterou začal řemeslník | not_sent | false |
 *
 * Kartu „Poslat nabídku?“ po ťuknuté slevě má `TradesmanRelayStateTest`.
 */

uses(CleanDatabase::class);

const UNSENT_ASKED = 'Dobrý den, kolik by stála podlaha v obýváku?';
const UNSENT_REPLY = 'Podlaha vyjde zhruba na 30 tisíc, přesně to řekne řemeslník po zaměření.';

beforeEach(function () {
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    TradesmanTurns::install();
    Outbound::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake();
    $this->scene = Appointments::scene();
    CustomerReplyCards::drain();
});

afterEach(fn () => Outbound::resetClock());

/** @return array<string, mixed> výtah karty `$card` pro tah řemeslníka */
function unsentOutcome(Appointments $scene, string $card): array
{
    $proposal = Proposals::load($scene->company, $card);

    return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => app(CardOutcomes::class)->of([$proposal->id => $proposal])[$proposal->id]));
}

/** @return array<string, mixed> táž karta ve složce Hlídače nad místností */
function unsentInDossier(Appointments $scene, string $room, string $card): array
{
    return array_column(Dossiers::of($scene->company, CueSubject::ROOM, $room)['settled_cards'], null, 'id')[$card] ?? [];
}

it('zamítnutá odpověď, po které zákazníkovi nic neodešlo: tah i Hlídač vidí, že čeká, dokud mu něco neodejde', function () {
    // Bára teď zahajovat nesmí, takže neodejde ani šablona „ozve se vám sám“.
    Outbound::window($this->scene->company, []);
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, UNSENT_ASKED, UNSENT_REPLY, 'decline');
    $facts = ['message' => ['text' => UNSENT_REPLY, 'status' => 'not_sent'], 'customer_waiting' => true];

    expect(unsentOutcome($this->scene, $reply['card']))->toMatchArray($facts)
        ->and(unsentInDossier($this->scene, $reply['room'], $reply['card']))->toMatchArray($facts);

    $this->travel(1)->minutes();
    expect(Outbound::send($this->scene->company, $reply['room'], new HandoffTemplate, InitiatedBy::Reply, $reply['input'])->ok())->toBeTrue()
        ->and(unsentOutcome($this->scene, $reply['card'])['customer_waiting'])->toBeFalse()
        ->and(unsentInDossier($this->scene, $reply['room'], $reply['card'])['customer_waiting'])->toBeFalse();
});

it('schválená odpověď odchází: o čekání nic; když ji řemeslník vrátí, zákazník čeká jako po „ne“', function () {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, UNSENT_ASKED, UNSENT_REPLY);
    $sent = unsentOutcome($this->scene, $reply['card']);
    $message = collect(Outbound::outgoing($this->scene->company, $reply['room']))->sole(fn (RoomMessage $message) => $message->proposal_id === $reply['card']);
    expect(Outbound::undo($this->scene->company, $message->id, Actor::tradesman($this->scene->company->id, $this->scene->workerId))->ok())->toBeTrue();
    $undone = unsentOutcome($this->scene, $reply['card']);

    expect($sent['message']['status'])->toBe('queued')
        ->and($sent)->not->toHaveKey('customer_waiting')
        ->and($undone['message']['status'])->toBe('undone')
        ->and($undone['customer_waiting'])->toBeTrue();
});

it('zamítnutá zpráva, kterou začal řemeslník: neodešla a zákazník na ni nečeká', function () {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, UNSENT_ASKED, UNSENT_REPLY, 'decline', dictatedBy: $this->scene->workerId);

    expect(unsentOutcome($this->scene, $reply['card']))->toMatchArray(['message' => ['text' => UNSENT_REPLY, 'status' => 'not_sent'], 'customer_waiting' => false]);
});
