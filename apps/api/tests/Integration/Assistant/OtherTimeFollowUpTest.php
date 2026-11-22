<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\AppointmentDay;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\AcceptedTime\AcceptedTimeClaim;
use App\Domain\Assistant\Tools\SuggestOtherTime\SuggestOtherTimeTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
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
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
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

const OFFER = 'Pan Hájek vám může nabídnout zaměření {claim:1}. Hodí se vám?';
const OFFERED = 'Pan Hájek vám může nabídnout zaměření ve čtvrtek 12. listopadu v 9:00. Hodí se vám?';

/**
 * Zákazník si v tahu podrží středu 9:00 (nebo `$slot` druhu `$kind`); vrátí ID termínu a karty k podržení.
 *
 * @param  TimeRange|list<TimeRange>|null  $slot
 */
function heldBySuggestion(mixed $test, TimeRange|array|null $slot = null, string $kind = 'survey'): array
{
    FakeModel::swap([HoldTurns::call(HoldTurns::input($slot ?? Appointments::slot('2026-11-11 09:00'), $test->scene->jobId, kind: $kind)), ReplyTurns::call('Středu 9:00 jsem podržela, ještě ji ověřím.'), ReplyTurns::checkPasses()]);
    Turns::run($test->company, $test->room);
    Turns::drainEvents();
    [$appointment] = HoldTurns::appointments($test->scene);

    return [$appointment->id, timeCards($test, 'appointment_request')[0]->id];
}

/**
 * Volání `suggest_other_time` s časem `$slot` (jedna nebo víc částí).
 *
 * @param  TimeRange|list<TimeRange>  $slot
 */
function suggestion(TimeRange|array $slot, string $id = 'call_time'): Reply
{
    $timezone = Timezone::fromName(Appointments::TIMEZONE);

    return Reply::withToolCall(SuggestOtherTimeTool::NAME, ['parts' => array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), is_array($slot) ? $slot : [$slot])], id: $id);
}

/**
 * Řemeslník ťukne „Jiný čas“ (nebo odpoví `$answer`), mezitím se stane `$meanwhile` a Bára v navazujícím tahu
 * navrhne `$slot`; vrátí model tahu.
 *
 * @param  array<string, string>  $answer
 */
function otherTimeAsked(mixed $test, string $request, TimeRange|array $slot, array $answer = ['option' => 'propose'], ?Closure $meanwhile = null): FakeModel
{
    CardAnswers::answer($test->scene, $request, $answer);
    if ($meanwhile !== null) {
        $meanwhile();
        Turns::drainEvents();
    }

    return FollowUpTurns::run(FollowUpTurns::job(), [suggestion($slot), ReplyTurns::call('Ten čas mu nesedí, hledám jiný a ozvu se.'), ReplyTurns::checkPasses()]);
}

/** Čas `$local` mezitím dostal domluvený termín jiného zákazníka: příkaz, který ho chce, neprojde (`time_taken`). */
function takenMeanwhile(mixed $test, string $local): void
{
    $test->scene->otherCustomer('602333444')->agreed(Appointments::slot($local));
}

/** Důvod neprovedení, jak ho Bára dostane ve vyřízení karty (krok k `proposal.settled`, #522). */
function settledReason(mixed $test, string $card): mixed
{
    return CompanyContext::run($test->company->id, fn () => AssistantStep::query()->where('proposal_id', $card)->orderByDesc('id')->first()?->result['reason'] ?? null);
}

/** @return array{int, int} zprávy řemeslníka v jeho rozhovoru a tahy nad rozhovorem (review #1081, S2) */
function tradesmanEcho(mixed $test): array
{
    return [
        CompanyContext::run($test->company->id, fn () => DB::table('conversation_entries')->where('kind', TextUserKind::NAME)->count()),
        Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation')->count(),
    ];
}

/** @return list<string> zprávy řemeslníkovi, že odpověď zákazník nedostal */
function unrelayed(mixed $test): array
{
    return array_values(array_filter(CardAnswers::notices($test->company), fn (string $text) => str_contains($text, 'nepodařilo předat')));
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
        ->and($card->payload)->toEqual(['kind' => 'appointment_time', 'appointment_id' => $appointment, 'version' => $this->scene->load($appointment)->version, 'parts' => [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']], 'held_parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]])
        ->and($card->turn_id)->toBe(FollowUpTurns::turns($this->company)[0]->id)
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(startsOf($this, $appointment))->toBe(['2026-11-11 09:00']);
});

it('2: potvrzený čas: podržení se přesune, čeká na zákazníka a Bára mu ho nabídne až po provedení, s `accepted_time` bez druhého schválení', function () {
    [$appointment, $request] = heldBySuggestion($this);
    otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:00'));
    [$card] = timeCards($this);
    $before = FollowUpTurns::outbound($this->company, $this->room);

    CardAnswers::answer($this->scene, $card->id, ['option' => 'confirm']);
    $jobs = Queue::pushed(RunFollowUpTurn::class);
    $model = FollowUpTurns::run($jobs[1], [ReplyTurns::call(OFFER, [['kind' => AcceptedTimeClaim::NAME, 'appointment_id' => $appointment]]), ReplyTurns::checkPasses()]);
    $input = json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true)[0];
    $words = collect(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]))->firstWhere('kind', 'tradesman_words');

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
        ->and($input['in_reply_to']['question'])->toContain("appointment_id {$appointment}")
        ->and($words['content']['question'])->toContain('čtvrtek 12. 11. od 9:00 do 10:00')
        ->not->toContain('appointment_id')->not->toContain('2026-11-12T09:00:00+01:00')
        // Původní podržený čas termín po přesunu už nemá; otázka karty ho nese, aby věta o něm oporu měla (#1184).
        ->and($input['in_reply_to']['question'])->toContain('Místo podrženého času 2026-11-11T09:00:00+01:00 až 2026-11-11T10:00:00+01:00, který ti nevyhovoval')
        ->and($words['content']['question'])->toContain('Místo podrženého času středa 11. 11. od 9:00 do 10:00')
        ->and(FollowUpTurns::outbound($this->company, $this->room))->toBe([...$before, OFFERED])
        ->and(CompanyContext::run($this->company->id, fn () => Proposal::query()->where('type', 'approval')->count()))->toBe(0);
});

it('2: příkaz karty neprojde: navazující tah nevznikne, zákazník nic nedostane a řemeslníkovi se nic nezapíše', function (Closure $meanwhile, bool $collides) {
    [$appointment, $request] = heldBySuggestion($this);
    otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:00'));
    [$card] = timeCards($this);
    $before = FollowUpTurns::outbound($this->company, $this->room);
    $echo = tradesmanEcho($this);
    $meanwhile($this);
    Turns::drainEvents();

    CardAnswers::answer($this->scene, $card->id, ['option' => 'confirm']);

    expect(Proposals::load($this->company, $card->id)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(settledReason($this, $card->id) === ProposeAppointmentTime::COLLIDES)->toBe($collides)
        ->and(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(1)
        ->and(tradesmanEcho($this))->toBe($echo)
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(startsOf($this, $appointment))->toBe(['2026-11-11 09:00'])
        ->and(FollowUpTurns::outbound($this->company, $this->room))->toBe($before);
})->with([
    // Domluvený termín čas zabere v kalendáři; podržení jiného zákazníka ho jen drží (review #1081, kolo 2, L1).
    'čas mezitím domluvil jiný zákazník' => [fn (mixed $test) => takenMeanwhile($test, '2026-11-12 09:00'), false],
    'čas si mezitím podržel jiný zákazník' => [function (mixed $test) {
        $other = $test->scene->otherCustomer();
        $other->held($other->customer(), Appointments::slot('2026-11-12 09:30'));
    }, true],
]);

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

it('3: vlastní slova u podržení: navazující tah a Bára podle nich dá kartu s časem', function () {
    [$appointment, $request] = heldBySuggestion($this);
    $words = 'Dej mu radši čtvrtek ráno.';

    $model = otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:00'), ['text' => $words]);
    $input = json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true)[0];
    [$card] = timeCards($this);

    expect($input)->toMatchArray(['body' => $words, 'from' => 'tradesman_answer'])
        ->and($input['in_reply_to']['question'])->toContain('(propose)')
        ->and($card->payload['appointment_id'])->toBe($appointment)
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('3: potvrzení a odmítnutí podržení navazující tah nespustí', function (string $option, AppointmentState $state) {
    [$appointment, $request] = heldBySuggestion($this);

    CardAnswers::answer($this->scene, $request, ['option' => $option]);

    expect(Proposals::load($this->company, $request)->outcome)->toBe(SettlementOutcome::Answered)
        ->and($this->scene->load($appointment)->state)->toBe($state);
    FollowUpTurns::assertNoJob();
})->with([
    'potvrdit' => ['confirm', AppointmentState::Agreed],
    'odmítnout' => ['decline', AppointmentState::Released],
]);

it('3: neprovedené potvrzení nebo odmítnutí podržení se řemeslníkovi nezapíše jako jeho zpráva', function (string $option) {
    [, $request] = heldBySuggestion($this);
    $echo = tradesmanEcho($this);
    // Bez doběhnutí událostí: karta ještě čeká, když řemeslník ťukne.
    takenMeanwhile($this, '2026-11-11 09:00');

    CardAnswers::answer($this->scene, $request, ['option' => $option]);

    expect(Proposals::load($this->company, $request)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(tradesmanEcho($this))->toBe($echo);
    FollowUpTurns::assertNoJob();
})->with(['confirm', 'decline']);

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

const OTHER_TIME_HELD_PARTS = [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']];
const OTHER_TIME_NEW_PARTS = [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']];

it('8: obsah karty s časem: nové i podržené části musí být čas v ISO 8601 s posunem a nic navíc (#1184)', function (array $parts, array $held) {
    $room = FollowUpTurns::room($this->company);

    $result = Proposals::send($this->company, Proposals::make('question', ['kind' => 'appointment_time', 'appointment_id' => '0190a0a0-0000-7000-8000-000000000001', 'version' => 1, 'parts' => $parts, 'held_parts' => $held], $room));

    expect($result->ok())->toBeFalse()
        ->and($result->rejectionCode(''))->toBe('invalid_payload');
})->with([
    'bez částí' => [[], OTHER_TIME_HELD_PARTS],
    'konec před začátkem' => [[['starts_at' => '2026-11-12T10:00:00+01:00', 'ends_at' => '2026-11-12T09:00:00+01:00']], OTHER_TIME_HELD_PARTS],
    'pole navíc' => [[['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00', 'note' => 'x']], OTHER_TIME_HELD_PARTS],
    'podržený čas: konec před začátkem' => [OTHER_TIME_NEW_PARTS, [['starts_at' => '2026-11-11T10:00:00+01:00', 'ends_at' => '2026-11-11T09:00:00+01:00']]],
    'podržený čas: pole navíc' => [OTHER_TIME_NEW_PARTS, [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00', 'note' => 'x']]],
]);

it('8: platný obsah karty s časem projde, takže odmítnutí výše jsou kvůli částem', function () {
    $room = FollowUpTurns::room($this->company);

    $result = Proposals::send($this->company, Proposals::make('question', ['kind' => 'appointment_time', 'appointment_id' => '0190a0a0-0000-7000-8000-000000000001', 'version' => 1, 'parts' => OTHER_TIME_NEW_PARTS, 'held_parts' => OTHER_TIME_HELD_PARTS], $room));

    expect($result->ok())->toBeTrue();
});

it('9: čas, který se kryje s čekajícím podržením jiného zákazníka: žádná karta a Bára dostane proč', function () {
    [, $request] = heldBySuggestion($this);
    $other = $this->scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-12 09:00'));

    $model = otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:30'));

    expect(ReplyTurns::results($model)[0][0])->toStartWith(SuggestOtherTimeTool::COLLIDES)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(timeCards($this))->toBe([]);
});

it('9: čas, který se kryje s nabídkou řemeslníka jinému zákazníkovi: žádná karta a Bára dostane proč (#1184)', function () {
    [, $request] = heldBySuggestion($this);
    $other = $this->scene->otherCustomer();
    $other->held($other->tradesman(), Appointments::slot('2026-11-12 09:00'));

    $model = otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:30'));

    expect(ReplyTurns::results($model)[0][0])->toStartWith(SuggestOtherTimeTool::COLLIDES)
        ->and(timeCards($this))->toBe([]);
});

it('10: podržení mezi „Jiný čas“ a navazujícím tahem skončí: nástroj neprojde', function (Closure $end) {
    [$appointment, $request] = heldBySuggestion($this);

    $model = otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:00'), meanwhile: fn () => Appointments::ok($end($this->scene, $appointment)));

    expect(ReplyTurns::results($model)[0][0])->toStartWith(SuggestOtherTimeTool::NOT_WAITING)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(timeCards($this))->toBe([]);
})->with([
    'řemeslník ho potvrdil' => [fn (Appointments $scene, string $id) => $scene->confirm($scene->tradesman(), $id)],
    'zákazník ho stáhl' => [fn (Appointments $scene, string $id) => $scene->cancel($scene->customer(), $id)],
]);

it('11: karta s časem čeká a podržení skončí: karta se stáhne a pozdní odpověď nic nespustí', function (Closure $end) {
    [$appointment, $request] = heldBySuggestion($this);
    otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:00'));
    [$card] = timeCards($this);

    $end($this, $appointment);
    Turns::drainEvents();

    expect(Proposals::load($this->company, $card->id)->outcome)->toBe(SettlementOutcome::Withdrawn)
        ->and(Proposals::answer($this->company, $this->scene->workerId, $card->id, ['option' => 'confirm'])->rejectionCode(''))->toBe('already_decided')
        ->and(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(1);
})->with([
    'zákazník ho stáhl' => [fn (mixed $test, string $id) => Appointments::ok($test->scene->cancel($test->scene->customer(), $id))],
    'vypršela lhůta' => [function (mixed $test) {
        $test->travelTo(Appointments::at('2026-11-10 12:01'));
        Appointments::timers();
    }],
]);

it('11: dvě karty s časem k témuž podržení: potvrzení první stáhne druhou', function () {
    [$appointment, $request] = heldBySuggestion($this);
    CardAnswers::answer($this->scene, $request, ['option' => 'propose']);
    FollowUpTurns::run(FollowUpTurns::job(), [
        suggestion(Appointments::slot('2026-11-12 09:00'), 'call_first'),
        suggestion(Appointments::slot('2026-11-13 09:00'), 'call_second'),
        ReplyTurns::call('Hledám vám jiný čas, ozvu se.'),
        ReplyTurns::checkPasses(),
    ]);
    [$first, $second] = timeCards($this);

    CardAnswers::answer($this->scene, $first->id, ['option' => 'confirm']);

    expect(Proposals::load($this->company, $second->id)->outcome)->toBe(SettlementOutcome::Withdrawn)
        ->and(Proposals::answer($this->company, $this->scene->workerId, $second->id, ['option' => 'confirm'])->rejectionCode(''))->toBe('already_decided')
        ->and(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(2)
        ->and(startsOf($this, $appointment))->toBe(['2026-11-12 09:00']);
});

it('12: „mluvím jen já“: řemeslník se jednou dozví, že nabídku zákazník nedostal, a jen po provedení', function (bool $fails) {
    [, $request] = heldBySuggestion($this);
    otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:00'));
    [$card] = timeCards($this);
    Outbound::silent($this->company, $this->scene->customerId);
    if ($fails) {
        takenMeanwhile($this, '2026-11-12 09:00');
        Turns::drainEvents();
    }

    CardAnswers::answer($this->scene, $card->id, ['option' => 'confirm']);
    CardAnswers::redeliver($this->company->id, $card->id);
    CardAnswers::redeliver($this->company->id, $card->id, 'proposal.settled');

    expect(Proposals::load($this->company, $card->id)->outcome)->toBe($fails ? SettlementOutcome::Failed : SettlementOutcome::Answered)
        ->and(unrelayed($this))->toHaveCount($fails ? 0 : 1)
        ->and(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(1);
})->with(['provedeno' => [false], 'neprovedeno' => [true]]);

it('9: práce na dvě části: srážka jen druhé části s podržením jiného zákazníka stačí k odmítnutí', function () {
    [, $request] = heldBySuggestion($this, [Appointments::slot('2026-11-11 08:00', 240), Appointments::slot('2026-11-12 08:00', 240)], 'work');
    $other = $this->scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-20 09:00'));

    $model = otherTimeAsked($this, $request, [Appointments::slot('2026-11-19 08:00', 240), Appointments::slot('2026-11-20 08:00', 240)]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(SuggestOtherTimeTool::COLLIDES)
        ->and(timeCards($this))->toBe([]);
});

it('13: po potvrzení Bára řekne zákazníkovi čas přes free_window a appointment; cizí čekající termín dál blokuje (#1184)', function () {
    [$appointment, $request] = heldBySuggestion($this);
    otherTimeAsked($this, $request, Appointments::slot('2026-11-12 09:00'));
    [$card] = timeCards($this);
    CardAnswers::answer($this->scene, $card->id, ['option' => 'confirm']);
    GrantedAreas::install(true);
    $other = $this->scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-12 10:00'));
    // První okno z výsledku `list_free_slots`, jak ho model dostal v promptu.
    $window = function (Prompt $prompt): string {
        foreach ($prompt->messages as $message) {
            foreach ($message->content as $block) {
                if ($block instanceof ToolResult) {
                    return json_decode(explode("\n", $block->content)[0], true)['body']['windows'][0]['id'];
                }
            }
        }
        throw new LogicException('Model nedostal výsledek list_free_slots.');
    };

    $model = FollowUpTurns::run(Queue::pushed(RunFollowUpTurn::class)[1], [
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-12', 'to' => '2026-11-12'], id: 'call_slots'),
        fn (Prompt $prompt) => ReplyTurns::call('Mám volno {claim:1}.', [['kind' => 'free_window', 'window_id' => $window($prompt), 'starts_at' => ['2026-11-12T09:00:00+01:00']]], 'call_first'),
        ReplyTurns::call('Počítáme s vámi {claim:1}.', [['kind' => 'appointment', 'appointment_id' => $appointment]], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);
    $windows = json_decode(explode("\n", ReplyTurns::results($model)[0][0])[0], true)['body']['windows'];

    // Okno 10–11 blokuje podržení jiného zákazníka, 9–10 je termín, který se tomuhle zákazníkovi nabízí.
    expect(array_map(fn (array $item) => [$item['starts_at'], $item['ends_at']], $windows))
        ->toBe([['2026-11-12T08:00:00+01:00', '2026-11-12T10:00:00+01:00'], ['2026-11-12T11:00:00+01:00', '2026-11-12T16:00:00+01:00']])
        ->and(ReplyTurns::results($model)[1][0])->toContain($appointment)
        ->and(ReplyTurns::results($model)[1][1])->toBeTrue()
        ->and(FollowUpTurns::outbound($this->company, $this->room))->toContain('Počítáme s vámi ve čtvrtek 12. listopadu v 9:00.');
});
