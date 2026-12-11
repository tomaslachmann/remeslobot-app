<?php

use App\Domain\Ai\Reply;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CancelMistakenAppointment\CancelMistakenAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * První zpráva zákazníkovi na zapsaný kontakt i u termínů (#1926, zakladatel 11. 12. 2026: „vzdy poslat na kontakt to
 * nedava smysl jinak.“). Nabídku termínu a zprávu z věty hlídají `OfferAppointmentToolTest`
 * a `DraftCustomerMessageToolTest`; tady přesun, zrušení se zprávou, zrušení omylu bez zprávy a původ zprávy.
 *
 * | situace | chování |
 * |---|---|
 * | přesun / zrušení termínu zákazníkovi jen se zapsaným číslem, bez místnosti | karta mu založí místnost, po schválení odejde SMS na číslo (`reply_to_id = null`) |
 * | zrušení omylem bez zprávy, zákazník jen se zapsaným číslem | neprojde (`customer_knows`): zprávu o zrušení dostat může |
 * | karta s původem `tradesman` bez tahu řemeslníka (nikdo ho nedoložil) | bere se jako `assistant`, první zprávu nepošle (`no_reply_channel`) |
 *
 * Scéna: Po–Pá 8–16, zaměření na hodinu; „teď“ je pondělí 9. 11. 2026 10:00; Jan Novák má jen zapsané číslo.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->novak = People::create($this->scene->company, 'Jan Novák', '+420602333444');
    $novak = new Appointments($this->scene->company, $this->scene->workerId, $this->novak, Jobs::create($this->scene->company, $this->novak));
    $this->agreedId = $novak->agreed(Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($this->agreedId, 'termín zákazníka bez místnosti z přípravy testu');
});

/** Čas `$local`, jak ho řekne člověk. */
function firstSpoken(string $local): string
{
    return SpokenTime::on(Appointments::at($local), Timezone::fromName(Appointments::TIMEZONE));
}

/**
 * Řemeslník napíše `$text`, Bára zavolá `$tool` se vstupem `$input` (kontrola proti jeho slovům projde, když `$checked`)
 * a krátce odpoví. Vrátí první řádek výsledku nástroje a jestli je to chyba.
 *
 * @param  array<string, mixed>  $input
 * @return array{0: string, 1: bool}
 */
function firstTurn(mixed $test, string $tool, array $input, string $text, bool $checked = true): array
{
    $call = fn () => Reply::withToolCall($tool, ['appointment_id' => $test->agreedId, ...$input, ...($checked ? ['claims' => TradesmanTurns::saidClaims($test->scene)] : [])], id: 'call_first');
    $model = TradesmanTurns::ask($test->scene, $text, [$call, ...($checked ? [ReplyTurns::checkPasses()] : []), Reply::withText('Hotovo.')]);
    [[$result, $error]] = ReplyTurns::results($model);
    Turns::drainEvents();

    return [explode("\n\n", $result)[0], $error];
}

/** Místnost Nováka, nebo `null`, když ji nemá. */
function firstRoom(mixed $test): ?string
{
    return CompanyContext::run($test->scene->company->id, fn () => RoomCustomer::roomIdOfPerson($test->novak));
}

/** @return list<RoomMessage> odchozí zprávy do místnosti Nováka */
function firstOutbound(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => RoomMessage::query()->where('room_id', firstRoom($test))->where('direction', MessageDirection::Outbound)->get()->all());
}

/** Řemeslník schválí jedinou kartu a exekutor ji provede. */
function firstApprove(mixed $test): Proposal
{
    $card = CompanyContext::run($test->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->sole());
    Proposals::answer($test->scene->company, $test->scene->workerId, $card->id, ['decision' => 'approve']);
    HoldTurns::consumers();
    Turns::drainEvents();

    return Proposals::load($test->scene->company, $card->id);
}

it('zákazník bez rozhovoru, jen se zapsaným číslem: karta mu založí místnost a po schválení odejde SMS na číslo', function (string $tool, array $input, string $ready, string $body) {
    expect(firstRoom($this))->toBeNull();

    [$result, $error] = firstTurn($this, $tool, $input, 'Nováka ve středu přesuň na čtvrtek na deset, nebo zruš.');
    $room = firstRoom($this);
    $card = firstApprove($this);
    $sent = firstOutbound($this);

    expect([$result, $error])->toBe([$ready, false])
        ->and($room)->not->toBeNull()
        ->and($card->subject_id)->toBe($room)
        ->and($card->outcome)->toBe(SettlementOutcome::Approved)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->channel->toBe('sms')->reply_to_id->toBeNull()->initiated_by->toBe(InitiatedBy::Tradesman)->body->toBe($body);
})->with([
    'přesun' => [RescheduleAppointmentTool::NAME, ['said' => 'přesuň', 'parts' => [['date' => '2026-11-12', 'from_time' => '10:00', 'to_time' => null]], 'text' => 'Dobrý den, hodilo by se vám {time:1}?'], RescheduleAppointmentTool::READY, 'Dobrý den, hodilo by se vám '.firstSpoken('2026-11-12 10:00').'?'],
    'zrušení' => [CancelAppointmentTool::NAME, ['said' => 'zruš', 'text' => 'Dobrý den, {time:1} to nestihnu, termín ruším.'], CancelAppointmentTool::READY, 'Dobrý den, '.firstSpoken('2026-11-11 09:00').' to nestihnu, termín ruším.'],
]);

it('zrušení omylem bez zprávy u zákazníka jen se zapsaným číslem neprojde: zprávu o zrušení dostat může', function () {
    [$result, $error] = firstTurn($this, CancelMistakenAppointmentTool::NAME, ['said' => 'zapsal omylem'], 'Nováka ve středu jsem zapsal omylem, zruš to.', checked: false);

    expect([$result, $error])->toBe([CancelMistakenAppointmentTool::CUSTOMER_KNOWS, true])
        ->and(CompanyContext::run($this->scene->company->id, fn () => Appointment::query()->findOrFail($this->agreedId)->state))->toBe(AppointmentState::Agreed)
        ->and(firstRoom($this))->toBeNull();
});

it('karta s původem řemeslníka bez jeho tahu první zprávu nepošle: bere se jako zpráva Báry', function () {
    $room = CompanyActions::run($this->scene->company, new OpenPersonRoom($this->novak), 'test:room', $this->scene->tradesman())->data['room_id'];
    $card = Proposals::approval($this->scene->company, $room, ['type' => 'customer_reply', 'input' => ['initiated_by' => 'tradesman', 'reply' => ['text' => 'Dobrý den.'], 'reply_to_input_id' => null]]);

    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(firstOutbound($this))->toBe([])
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(ProposalWording::class)->answer(Proposals::load($this->scene->company, $card))))->toBe('Schváleno, ale nešlo to: Zákazníkovi není kam napsat, žádná jeho zpráva tu není.');
});
