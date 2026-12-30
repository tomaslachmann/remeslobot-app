<?php

use App\Domain\Ai\Reply;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CancelMistakenAppointment\CancelMistakenAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Users\NamedMembers;

/*
 * První zpráva zákazníkovi na zapsaný kontakt i u termínů (#1926, zakladatel 11. 12. 2026: „vzdy poslat na kontakt to
 * nedava smysl jinak.“). Nabídku termínu a zprávu z věty hlídají `OfferAppointmentToolTest`
 * a `WriteCustomerTradesmanTest`; tady přesun, zrušení se zprávou, zrušení omylu bez zprávy a původ zprávy.
 *
 * | situace | chování |
 * |---|---|
 * | přesun / zrušení termínu zákazníkovi jen se zapsaným číslem, bez místnosti | karta mu založí místnost, po schválení odejde SMS na číslo (`reply_to_id = null`) jako Bářina zpráva bez podpisu (představení přidá převzetí, #2064) |
 * | zrušení omylem bez zprávy, zákazník jen se zapsaným číslem | neprojde (`customer_knows`): zprávu o zrušení dostat může |
 * | zákazník mezi kartou a schválením napsal | zpráva odejde jako odpověď na jeho zprávu jeho kanálem |
 * | karta s původem `tradesman` bez tahu, z tahu zákazníka nebo z tahu cizí firmy (nikdo ho nedoložil) | bere se jako `assistant`/`reply`, první zprávu nepošle (`no_reply_channel`) |
 *
 * Scéna: Po–Pá 8–16, zaměření na hodinu; „teď“ je pondělí 9. 11. 2026 10:00; Jan Novák má jen zapsané číslo.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    // I hodiny databáze: podle nich zpráva po souhlasu v noci čeká na ráno a test by jinak závisel na skutečné hodině.
    Outbound::at('2026-11-09 10:00');
    $company = Companies::create('Hájek podlahy');
    $this->scene = Appointments::scene($company, workerId: NamedMembers::add($company, 'Jan Hájek', 'male', null)->id);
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
    $call = fn () => Reply::withToolCall($tool, ['appointment_id' => $test->agreedId, ...$input], id: 'call_first');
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
    'přesun' => [RescheduleAppointmentTool::NAME, ['said' => 'přesuň', 'parts' => [['date' => '2026-11-12', 'from_time' => '10:00', 'to_time' => null]], 'text' => 'Pan Hájek potřebuje termín přesunout. Hodilo by se vám {time:1}?'], RescheduleAppointmentTool::READY, 'Pan Hájek potřebuje termín přesunout. Hodilo by se vám '.firstSpoken('2026-11-12 10:00')."?\nTermín prosím potvrďte nejpozději v úterý 10. listopadu ve 12:00."],
    'zrušení' => [CancelAppointmentTool::NAME, ['said' => 'zruš', 'text' => 'Pan Hájek {time:1} bohužel nestihne, termín ruší.'], CancelAppointmentTool::READY, 'Pan Hájek '.firstSpoken('2026-11-11 09:00').' bohužel nestihne, termín ruší.'],
]);

it('zrušení omylem bez zprávy u zákazníka jen se zapsaným číslem neprojde: zprávu o zrušení dostat může', function () {
    [$result, $error] = firstTurn($this, CancelMistakenAppointmentTool::NAME, ['said' => 'zapsal omylem'], 'Nováka ve středu jsem zapsal omylem, zruš to.', checked: false);

    expect([$result, $error])->toBe([CancelMistakenAppointmentTool::CUSTOMER_KNOWS, true])
        ->and(CompanyContext::run($this->scene->company->id, fn () => Appointment::query()->findOrFail($this->agreedId)->state))->toBe(AppointmentState::Agreed)
        ->and(firstRoom($this))->toBeNull();
});

it('zákazník mezi kartou a schválením napsal: zpráva odejde jako odpověď na jeho zprávu jeho kanálem, ne na zapsané číslo', function () {
    [$result] = firstTurn($this, RescheduleAppointmentTool::NAME, ['said' => 'přesuň', 'parts' => [['date' => '2026-11-12', 'from_time' => '10:00', 'to_time' => null]], 'text' => 'Pan Hájek potřebuje termín přesunout. Hodilo by se vám {time:1}?'], 'Nováka ve středu přesuň na čtvrtek na deset.');
    $wrote = Rooms::receive($this->scene->company, new IncomingMessage('storefront', 'storefront', (string) Str::uuid7(), 'Dobrý den, středa mi nevyjde.', senderPersonId: $this->novak));
    $card = firstApprove($this);
    $sent = firstOutbound($this);

    expect($result)->toBe(RescheduleAppointmentTool::READY)
        ->and($wrote->roomId)->toBe(firstRoom($this))
        ->and($card->outcome)->toBe(SettlementOutcome::Approved)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->channel->toBe('storefront')->reply_to_id->toBe($wrote->messageId);
});

it('karta s původem řemeslníka, který ho nedoložil, první zprávu nepošle: bere se jako zpráva Báry', function (Closure $turn) {
    $room = CompanyActions::run($this->scene->company, new OpenPersonRoom($this->novak), 'test:room', $this->scene->tradesman())->data['room_id'];
    $command = ['type' => 'customer_reply', 'input' => ['initiated_by' => 'tradesman', 'reply' => ['text' => 'Dobrý den.'], 'reply_to_input_id' => null]];
    $card = Proposals::id(Proposals::send($this->scene->company, Proposals::make('approval', ['text' => 'Poslat Novákovi odpověď?', 'command' => $command], $room, turnId: $turn($this, $room))));

    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(firstOutbound($this))->toBe([])
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(ProposalWording::class)->answer(Proposals::load($this->scene->company, $card))))->toBe('Schváleno, ale nešlo to: Zákazníkovi není kam napsat, žádná jeho zpráva tu není.');
})->with([
    'bez tahu' => [fn (mixed $test, string $room): ?string => null],
    'z tahu zákazníka' => [fn (mixed $test, string $room): string => Turns::finished($test->scene->company, AssistantMode::Customer, $room)],
    'z tahu řemeslníka cizí firmy' => [fn (mixed $test, string $room): string => Turns::finished(Companies::create('Cizí s.r.o.'), AssistantMode::Tradesman, $test->scene->workerId, 'conversation')],
]);
