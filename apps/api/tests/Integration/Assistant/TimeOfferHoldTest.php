<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Slot\SlotClaim;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Time\TimeRange;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ScriptClock;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Časy, které Bára zákazníkovi nabídla (#714). Podržení se podle nabídky neřídí, lhůtu má jednu pro každý čas
 * (`HoldDeadline`, zakladatel 3. 12. 2026: „nadefinovat spravne jednou misto lepit vyjimky“); co Bára dostane, když čas
 * zákazník chce až potom, co ho obsadili nebo co už se nestihne ověřit, je tady. Nabídka je z pondělí 9. 11. 2026 10:00.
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
        ->and(ReplyTurns::checkInstructions($check))->toContain('Buď se parťák v tomhle tahu podíval do jeho volných časů (podklad calendar_checked)', 'Nebo to řekl sám řemeslník: plyne to z jeho slov v tradesman_words', 'Bez obojího je to nález.', 'Že se čas nestihne ověřit, nic neslibuje a oporu nepotřebuje.');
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
