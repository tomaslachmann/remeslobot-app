<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\FakeModel;
use App\Domain\Appointments\Offers\RecordTimeOffers;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Slot\SlotClaim;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ScriptClock;
use Tests\Support\Assistant\TimeOfferFixtures;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Časy, které Bára zákazníkovi nabídla, se zapíšou (#714): z odpovědi, která odešla, i ze schválené karty, jen ve
 * firmě a jen za systém. Podržení se podle nabídky neřídí, lhůtu má jednu pro každý čas (`HoldDeadline`, zakladatel
 * 3. 12. 2026: „nadefinovat spravne jednou misto lepit vyjimky“); co Bára dostane, když čas zákazník chce až potom,
 * co ho obsadili nebo co už se nestihne ověřit, je tady. Nabídka je z pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

const OFFERED_WEDNESDAY = '2026-11-11 08:00';

/** Chvíle nabídky: hodiny testu i scénáře tahu. */
const OFFER_HOLD_NOW = '2026-11-09 10:00';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at(OFFER_HOLD_NOW));
    ScriptClock::pin(Appointments::at(OFFER_HOLD_NOW));
});

afterEach(fn () => Turns::repairInserts());

/** @return list<string> ID zpráv s nabídkami firmy scény */
function offeredMessages(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('time_offers')->pluck('message_id')->all());
}

it('nabídku jiné firmy firma nevidí a na cizí zprávu ji nezapíše', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(Companies::create('Novák instalace'));
    $during = Appointments::slot(OFFERED_WEDNESDAY);
    $bMessage = TimeOfferFixtures::offer($b, $during);

    expect(CompanyActions::count($a->company, 'time_offers'))->toBe(0)
        ->and(CompanyActions::count($b->company, 'time_offers'))->toBe(1)
        ->and(fn () => CompanyActions::run($a->company, new RecordTimeOffers($a->customerId, $bMessage, CarbonImmutable::now()->toIso8601String(), TimeOfferFixtures::rows($a, $during))))->toThrow(QueryException::class);
});

it('strana zákazníka si nabídku sama nezapíše', function (Closure $actor) {
    $scene = Appointments::scene();
    $during = Appointments::slot(OFFERED_WEDNESDAY);
    $message = RecordingOutbound::write($scene->company, HoldTurns::room($scene));

    $result = CompanyActions::run($scene->company, new RecordTimeOffers($scene->customerId, $message, CarbonImmutable::now()->toIso8601String(), TimeOfferFixtures::rows($scene, $during)), actor: $actor($scene));

    expect($result->ok())->toBeFalse()
        ->and(CompanyActions::count($scene->company, 'time_offers'))->toBe(0);
})->with([
    'zákazník přes odkaz' => [fn (Appointments $scene) => $scene->customer()],
    'parťák v rozhovoru se zákazníkem' => [fn (Appointments $scene) => $scene->assistant()],
]);

it('odpověď, která odešla sama, zapíše nabídku s chvílí začátku tahu', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId, onlyType: SlotClaim::class);
    [$room, $during] = TimeOfferFixtures::offerInTurn($scene, Appointments::at(OFFER_HOLD_NOW));

    $row = CompanyContext::run($scene->company->id, fn () => DB::table('time_offers')->sole());
    $started = CompanyContext::run($scene->company->id, fn () => DB::table('assistant_turns')->orderByDesc('created_at')->value('created_at'));

    expect(CarbonImmutable::parse($row->offered_at)->equalTo(CarbonImmutable::parse($started)->startOfSecond()))->toBeTrue()
        ->and(CarbonImmutable::parse($row->starts_at)->equalTo($during->start))->toBeTrue()
        ->and(Turns::outbound($scene->company, $room))->toHaveCount(1);
});

it('odpověď, kterou odchozí zprávy odmítly, nabídku nezapíše', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId, onlyType: SlotClaim::class);
    RecordingOutbound::reset();
    RecordingOutbound::$rejectWith = 'silent_mode';

    TimeOfferFixtures::offerInTurn($scene, Appointments::at(OFFER_HOLD_NOW));

    expect(offeredMessages($scene))->toBe([]);
});

it('karta nabídku nezapíše, až když ji řemeslník schválí a odejde', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    TimeOfferFixtures::offerInTurn($scene, Appointments::at(OFFER_HOLD_NOW));

    expect(offeredMessages($scene))->toBe([]);

    Proposals::answer($scene->company, $scene->workerId, TimeOfferFixtures::approvalCard($scene), ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect(offeredMessages($scene))->toHaveCount(1);
});

it('zákazník v dalším tahu sáhne po čase, který mezitím obsadili: Bára dostane důvod a jiné volné časy', function (Closure $meanwhile, string $reason) {
    $scene = Appointments::scene();
    $during = Appointments::slot(OFFERED_WEDNESDAY);
    $meanwhile($scene, $during);
    Rooms::sms($scene->company, '777123456', 'Středa v 8 super.');

    $outcome = HoldTurns::turn($scene, HoldTurns::input($during, $scene->jobId));

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toContain($reason)
        ->and(HoldTurns::freeSlots($outcome))->not->toBe([]);
})->with([
    'obsazený' => [fn (Appointments $scene, TimeRange $during) => $scene->agreed($during), 'volný není'],
    'po večeru před termínem' => [fn () => test()->travelTo(Appointments::at('2026-11-10 19:00')), 'nestihne ověřit'],
]);

it('stejný klíč nabídku nezdvojí a přehraná schválená zpráva taky ne', function () {
    $scene = Appointments::scene();
    $during = Appointments::slot(OFFERED_WEDNESDAY);
    $message = RecordingOutbound::write($scene->company, HoldTurns::room($scene));
    $action = new RecordTimeOffers($scene->customerId, $message, CarbonImmutable::now()->toIso8601String(), TimeOfferFixtures::rows($scene, $during));

    CompanyActions::run($scene->company, $action, 'nabidka');
    CompanyActions::run($scene->company, $action, 'nabidka');
    expect(CompanyActions::count($scene->company, 'time_offers'))->toBe(1);

    GrantedAreas::install(false);
    TimeOfferFixtures::offerInTurn($scene, Appointments::at(OFFER_HOLD_NOW));
    $card = TimeOfferFixtures::approvalCard($scene);
    Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    $proposal = Proposals::load($scene->company, $card);
    $approved = new ApprovedCommand($scene->company->id, (string) $proposal->answered_by, $card, $proposal->payload_hash, new SubjectRef($proposal->subject_type, $proposal->subject_id), $proposal->payload['command']['input'], [], "proposal:{$card}:command");
    CompanyContext::run($scene->company->id, fn () => app(CustomerReplyCommand::class)->execute(Actor::assistant($scene->company->id)->under(VerdictCeiling::explicit()), $approved));

    expect(CompanyActions::count($scene->company, 'time_offers'))->toBe(2);
});

it('věta, že chtěný čas nejde: kontrola dostane oporu jen pro druhý čas a pravidlo, že bez pohledu do kalendáře a bez slov řemeslníka je to nález (#1208)', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    GrantedAreas::install(true, onlyFor: $scene->customerId, onlyType: SlotClaim::class);
    $slot = app(Script::class)->for($scene->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-09 10:00'))->slots[1];
    $model = FakeModel::swap([ReplyTurns::call('Ve čtvrtek v 10 to nejde, ale mám {claim:1}.', [['kind' => 'slot', 'slot_id' => $slot->id]]), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);
    $check = ReplyTurns::checkCalls($model)[0];

    expect(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Ve čtvrtek v 10 to nejde, ale mám ve středu 11. listopadu v 8:00.'])
        ->and(array_column(ReplyTurns::checkedClaims($check), 'kind'))->toBe(['slot'])
        ->and($check->stablePrefix[0]->text)->toContain('Buď se parťák v tomhle tahu podíval do jeho volných časů (podklad calendar_checked)', 'Nebo to řekl sám řemeslník: plyne to z jeho slov v tradesman_words', 'Bez obojího je to nález.', 'Že se čas nestihne ověřit, nic neslibuje a oporu nepotřebuje.');
});

it('jiný čas bez opory neodejde, ani vedle věty, že chtěný čas nejde', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    GrantedAreas::install(true, onlyFor: $scene->customerId, onlyType: SlotClaim::class);
    $model = FakeModel::swap([
        ReplyTurns::call('Ve čtvrtek v 10 to nejde, ale mám v pátek v 10.'), ReplyTurns::checkFinds('v pátek v 10'),
        ReplyTurns::call('Ve čtvrtek v 10 to nejde, ale v pátek ano.', [], 'call_second'), ReplyTurns::checkFinds('v pátek'),
    ]);

    Turns::run($scene->company, $room);

    [$text, $isError] = ReplyTurns::results($model)[0];

    expect($isError)->toBeTrue()
        ->and($text)->toContain('v pátek v 10')
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});
