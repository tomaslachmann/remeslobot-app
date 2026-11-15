<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\AppointmentDay;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Tools\SuggestOtherTime\SuggestOtherTimeTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * „Jiný čas“ u podržení (#1073; zakladatel 14. 11. 2026: „Bára navrhne čas sama (Recommended)“): řemeslník ťukne
 * „Jiný čas“, Bára v navazujícím tahu vybere čas a dá ho řemeslníkovi na kartu; po potvrzení se podržení přesune
 * na nový čas, čeká na zákazníka a Bára mu čas nabídne. Přes šev: tah zákazníka s `hold_appointment`, odpovědi
 * řemeslníka, konzumenti událostí a joby navazujících tahů s fake modelem.
 * „Teď“ je pondělí 9. 11. 2026 10:00, lhůta podržení úterý 10. 11. 12:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
    $this->company = $this->scene->company;
    $this->room = HoldTurns::room($this->scene);
});

const OFFER = 'Řemeslník vám může nabídnout čtvrtek 12. 11. v 9:00. Hodí se vám?';

/** Zákazník si v tahu podrží středu 9:00; vrátí ID termínu a karty k podržení. */
function heldBySuggestion(mixed $test): array
{
    FakeModel::swap([HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $test->scene->jobId)), ReplyTurns::call('Středu 9:00 jsem podržela, ještě ji ověřím.'), ReplyTurns::checkPasses()]);
    Turns::run($test->company, $test->room);
    Turns::drainEvents();
    [$appointment] = HoldTurns::appointments($test->scene);

    return [$appointment->id, timeCards($test, 'appointment_request')[0]->id];
}

/** Volání `suggest_other_time` s časem `$slot`. */
function suggestion(TimeRange $slot, string $id = 'call_time'): Reply
{
    return Reply::withToolCall(SuggestOtherTimeTool::NAME, ['parts' => [IsoTimeRange::toFieldsIn($slot, Timezone::fromName(Appointments::TIMEZONE))]], id: $id);
}

/** Řemeslník ťukne „Jiný čas“ a Bára v navazujícím tahu navrhne `$slot`; vrátí model tahu. */
function otherTimeAsked(mixed $test, string $request, TimeRange $slot): FakeModel
{
    CardAnswers::answer($test->scene, $request, ['option' => 'propose']);

    return FollowUpTurns::run(FollowUpTurns::job(), [suggestion($slot), ReplyTurns::call('Ten čas mu nesedí, hledám jiný a ozvu se.'), ReplyTurns::checkPasses()]);
}

/** @return list<Proposal> otázky firmy s obsahem `$kind` od nejstarší */
function timeCards(mixed $test, string $kind = 'appointment_time'): array
{
    return CompanyContext::run($test->company->id, fn () => array_values(Proposal::query()->where('type', 'question')->where('payload->kind', $kind)->orderBy('created_at')->get()->all()));
}

/** @return list<string> lokální začátky částí termínu */
function startsOf(mixed $test, string $appointment): array
{
    return CompanyContext::run($test->company->id, fn () => AppointmentDay::query()->where('appointment_id', $appointment)->get()
        ->map(fn (AppointmentDay $day) => $day->starts_at->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'))->all());
}

it('1: „Jiný čas“ spustí navazující tah; Bára dostane, na co řemeslník odpověděl, a dá mu kartu s časem k témuž podržení', function () {
    [$appointment, $request] = heldBySuggestion($this);

    $model = otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:00'));
    $input = json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true)[0];
    [$card] = timeCards($this);

    expect(Queue::pushed(RunFollowUpTurn::class)[0]->proposalId)->toBe($request)
        ->and($input)->toMatchArray(['body' => 'propose', 'from' => 'tradesman_answer'])
        ->and($input['in_reply_to']['question'])->toContain('(propose)')
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(SuggestOtherTimeTool::ASKED)
        ->and($card->payload)->toEqual(['kind' => 'appointment_time', 'appointment_id' => $appointment, 'version' => $this->scene->load($appointment)->version, 'parts' => [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']]])
        ->and($card->turn_id)->toBe(FollowUpTurns::turns($this->company)[0]->id)
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(startsOf($this, $appointment))->toBe(['2026-11-11 09:00']);
});

it('2: potvrzený čas: podržení se přesune, čeká na zákazníka a Bára mu ho nabídne až po provedení', function () {
    [$appointment, $request] = heldBySuggestion($this);
    otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:00'));
    [$card] = timeCards($this);
    $before = FollowUpTurns::outbound($this->company, $this->room);

    CardAnswers::answer($this->scene, $card->id, ['option' => 'confirm']);
    $jobs = Queue::pushed(RunFollowUpTurn::class);
    $model = FollowUpTurns::run($jobs[1], [ReplyTurns::call(OFFER), ReplyTurns::checkPasses()]);
    $input = json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true)[0];

    // Původní čas se uvolnil přesunem téhož termínu: nový termín ani uvolnění nevznikly (rozhodnutí orchestrátora k #1073).
    expect($jobs)->toHaveCount(2)
        ->and($jobs[1]->proposalId)->toBe($card->id)
        ->and(Proposals::load($this->company, $card->id)->outcome)->toBe(SettlementOutcome::Answered)
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(1)
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(startsOf($this, $appointment))->toBe(['2026-11-12 09:00'])
        ->and(array_column($this->scene->events(), 'type'))->not->toContain('appointment.released')
        ->and($input)->toMatchArray(['body' => 'confirm', 'from' => 'tradesman_answer'])
        ->and($input['in_reply_to']['question'])->toContain('2026-11-12T09:00:00+01:00')
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0]['content']['question'])->toContain('2026-11-12T09:00:00+01:00')
        ->and(FollowUpTurns::outbound($this->company, $this->room))->toBe([...$before, OFFER]);
});

it('2: příkaz karty neprojde: navazující tah nevznikne a zákazník nic nedostane', function () {
    [$appointment, $request] = heldBySuggestion($this);
    otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:00'));
    [$card] = timeCards($this);
    $before = FollowUpTurns::outbound($this->company, $this->room);
    // Termín se mezitím změnil jinou cestou: odpověď na starou verzi akce odmítne.
    DB::connection(Connections::OWNER)->table('appointments')->where('id', $appointment)->increment('version');

    CardAnswers::answer($this->scene, $card->id, ['option' => 'confirm']);

    expect(Proposals::load($this->company, $card->id)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(1)
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(FollowUpTurns::outbound($this->company, $this->room))->toBe($before);
});

it('3: oprava vlastními slovy: navazující tah a Bára podle ní dá novou kartu, podržení se zatím nemění', function () {
    [$appointment, $request] = heldBySuggestion($this);
    otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:00'));
    [$first] = timeCards($this);
    $words = 'Ve čtvrtek nemůžu, dej mu radši pátek ráno.';

    CardAnswers::answer($this->scene, $first->id, ['text' => $words]);
    $jobs = Queue::pushed(RunFollowUpTurn::class);
    $model = FollowUpTurns::run($jobs[1], [suggestion(Appointments::slot('2026-11-13 09:00')), ReplyTurns::call('Ještě to ladím s řemeslníkem, ozvu se.'), ReplyTurns::checkPasses()]);
    $cards = timeCards($this);

    expect($jobs)->toHaveCount(2)
        ->and(json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true)[0])->toMatchArray(['body' => $words, 'from' => 'tradesman_answer'])
        ->and($cards)->toHaveCount(2)
        ->and($cards[1]->payload['parts'])->toEqual([['starts_at' => '2026-11-13T09:00:00+01:00', 'ends_at' => '2026-11-13T10:00:00+01:00']])
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(startsOf($this, $appointment))->toBe(['2026-11-11 09:00']);
});

it('4: čas, který podržet nejde: žádná karta a Bára dostane proč', function () {
    [, $request] = heldBySuggestion($this);

    // Úterý 9:00 je před lhůtou na potvrzení (úterý 12:00).
    $model = otherTimeAsked($this, $request, Appointments::slot('2026-11-10 09:00'));
    [$text, $isError] = ReplyTurns::results($model)[0];

    expect($isError)->toBeTrue()
        ->and($text)->toStartWith('Ten čas navrhnout nejde:')
        ->and(timeCards($this))->toBe([]);
});

it('5: mimo navazující tah nástroj neprojde', function () {
    heldBySuggestion($this);
    Rooms::sms($this->company, '777123456', 'A nešlo by to jindy?');
    $model = FakeModel::swap([suggestion(Appointments::slot('2026-11-12 09:00')), ReplyTurns::call('Ozvu se.'), ReplyTurns::checkPasses()]);

    Turns::run($this->company, $this->room);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(SuggestOtherTimeTool::NOT_HERE)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(timeCards($this))->toBe([]);
});

it('6: navazující tah ke kartě bez podržení: nástroj neprojde', function () {
    $card = CardAnswers::ask($this->company, $this->room);

    CardAnswers::answer($this->scene, $card, ['option' => CardAnswers::OPTION]);
    $model = FollowUpTurns::run(FollowUpTurns::job(), [suggestion(Appointments::slot('2026-11-12 09:00')), ReplyTurns::call(CardAnswers::REPLY), ReplyTurns::checkPasses()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(SuggestOtherTimeTool::NOT_WAITING)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(timeCards($this))->toBe([]);
});

it('7: jiná firma na kartu s časem neodpoví a termín se nehne', function () {
    [$appointment, $request] = heldBySuggestion($this);
    otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:00'));
    [$card] = timeCards($this);
    $other = Companies::create('Cizí firma');

    expect(fn () => Proposals::answer($other, Proposals::tradesman($other), $card->id, ['option' => 'confirm']))->toThrow(ModelNotFoundException::class);
    Turns::drainEvents();

    expect(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(1)
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('8: obsah karty s časem: části musí být čas v ISO 8601 s posunem a nic navíc', function (array $parts) {
    $room = FollowUpTurns::room($this->company);

    $result = Proposals::send($this->company, Proposals::make('question', ['kind' => 'appointment_time', 'appointment_id' => '0190a0a0-0000-7000-8000-000000000001', 'version' => 1, 'parts' => $parts], $room));

    expect($result->ok())->toBeFalse()
        ->and($result->rejectionCode(''))->toBe('invalid_payload');
})->with([
    'bez částí' => [[]],
    'konec před začátkem' => [[['starts_at' => '2026-11-12T10:00:00+01:00', 'ends_at' => '2026-11-12T09:00:00+01:00']]],
    'pole navíc' => [[['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00', 'note' => 'x']]],
]);
