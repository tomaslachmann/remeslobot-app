<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\CheckedText\CheckedText;
use App\Domain\Assistant\Tools\CheckedText\CheckedTextScope;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Draft\ReplyAttempts;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Šev sdíleného jádra textu po kontrole (#1281 A1): místnost dává volající, ne subjekt tahu. Tah je nad místností
 * zákaznice A a text jde do místnosti zákazníka B (jako v A2 z myšlení). Opora tvrzení, rozsah povolení oblasti
 * u stropu brány i zprávy zákazníka pro kontrolu jsou z místnosti B. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

const CHECKED_TEXT_B_PHONE = '602111222';

beforeEach(function () {
    Turns::registerTestModules();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->a = Appointments::scene();
    $this->b = $this->a->otherCustomer(CHECKED_TEXT_B_PHONE);
    $this->appointment = $this->b->agreed(Appointments::slot('2026-11-11 09:00'));
    Rooms::sms($this->b->company, CHECKED_TEXT_B_PHONE, 'Tady zákazník B.');
    $this->roomA = HoldTurns::room($this->a);
    $this->roomB = HoldTurns::room($this->b);
    $last = (string) Rooms::sms($this->a->company, '777123456', 'Tady zákaznice A.')->messageId;
    $this->turn = app(TurnJournal::class)->start($this->a->company->id, AssistantMode::Customer, RoomTurnSubject::NAME, $this->roomA, null, $last, 'test')
        ?? throw new LogicException('Tah místnosti nevznikl.');
});

afterEach(fn () => Turns::repairInserts());

/** Volání s tvrzením domluveného termínu zákazníka B. */
function checkedTextCall(string $appointment): ToolCall
{
    return new ToolCall('call_reply', ReplyCustomerTool::NAME, json_encode([
        'text' => 'Přijedeme {claim:1}.',
        'claims' => [['kind' => AppointmentClaim::NAME, 'appointment_id' => $appointment]],
    ], JSON_THROW_ON_ERROR));
}

/** Strop brány „proveď a oznam“ s povolenou oblastí v rozsahu zákazníka `$person`. */
function checkedTextGranted(string $person): VerdictCeiling
{
    return VerdictCeiling::gate(Verdict::ExecuteAndNotify, $person, true);
}

/** Jádro s místností `$room` za asistenta pod stropem `$ceiling`; bez `$ceiling` za asistenta bez stropu z brány. */
function checkedTextOf(AssistantTurn $turn, string $room, ?VerdictCeiling $ceiling, bool $sends, string $appointment): mixed
{
    $actor = Actor::assistant($turn->companyId);
    $actor = $ceiling === null ? $actor : $actor->under($ceiling);
    $scope = new CheckedTextScope($room, CustomerReplyCheck::NAME, app(ReplyAttempts::class), $sends);

    return app(CheckedText::class)->of(checkedTextCall($appointment), new ToolRun($turn, "turn:{$turn->id}:1:0", $actor), $scope);
}

it('tvrzení ověří scénář zákazníka místnosti, kterou dá volající, ne subjektu tahu', function () {
    $claims = app(ReplyClaims::class);
    $call = checkedTextCall($this->appointment);

    expect($claims->inRoom($call, $this->turn, $this->roomB)[1][0]['support'])->not->toBeNull()
        ->and($claims->of($call, $this->turn)[1][0]['support'])->toBeNull();
});

it('zprávy zákazníka pro kontrolu jsou z místnosti, kterou dá volající', function () {
    $facts = app(CheckFacts::class);

    expect(array_column($facts->customerSaidIn($this->turn, $this->roomB), 'body'))->toBe(['Dobrý den, kape mi baterie.', 'Tady zákazník B.'])
        ->and(array_column($facts->customerSaidIn($this->turn, $this->roomA), 'body'))->toBe(['Dobrý den, kape mi baterie.', 'Tady zákaznice A.']);
});

it('jádro složí text z tvrzení zákazníka B a kontrola dostane jeho zprávy', function () {
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    $text = checkedTextOf($this->turn, $this->roomB, checkedTextGranted($this->b->customerId), false, $this->appointment);

    expect($text)->toBeArray()
        ->and($text['text'])->toStartWith('Přijedeme ve středu 11. listopadu')
        ->and(array_column(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['customer_said'], 'body'))->toBe(['Dobrý den, kape mi baterie.', 'Tady zákazník B.']);
});

it('strop brány se u textu, který odejde hned, počítá v rozsahu zákazníka místnosti, kterou dá volající', function () {
    GrantedAreas::install(true, onlyFor: $this->b->customerId);
    FakeModel::swap([ReplyTurns::checkPasses()]);

    $text = checkedTextOf($this->turn, $this->roomB, checkedTextGranted($this->b->customerId), true, $this->appointment);

    expect(GrantedAreas::$scopes)->toBe([$this->b->customerId])
        ->and($text)->toBeArray();
});

it('text, který odejde hned, bez stropu z brány neodejde ani s povolenou oblastí: platí nejpřísnější strop', function () {
    GrantedAreas::install(true, onlyFor: $this->b->customerId);
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    $text = checkedTextOf($this->turn, $this->roomB, null, true, $this->appointment);

    expect($text)->toBeInstanceOf(ToolOutcome::class)
        ->and($text->text)->toStartWith(ReplyCustomerTool::NOT_SENT)
        ->and(ReplyTurns::checkCalls($model))->toBe([]);
});

it('text, který odejde hned, pod stropem brány nižším než rozhodnutí o tvrzení neodejde ani s povolenou oblastí', function () {
    GrantedAreas::install(true, onlyFor: $this->b->customerId);
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    $text = checkedTextOf($this->turn, $this->roomB, VerdictCeiling::gate(Verdict::Execute, $this->b->customerId, false), true, $this->appointment);

    expect($text)->toBeInstanceOf(ToolOutcome::class)
        ->and($text->text)->toStartWith(ReplyCustomerTool::NOT_SENT)
        ->and(ReplyTurns::checkCalls($model))->toBe([]);
});
