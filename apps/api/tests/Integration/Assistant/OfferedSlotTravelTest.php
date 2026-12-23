<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use Illuminate\Support\Str;
use App\Domain\Push\Categories\Question\QuestionPush;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Actions\Actions;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Script\ScriptSlot;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow\FreeWindowClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Slot\SlotClaim;
use App\Domain\Assistant\Tools\SuggestOtherTime\SuggestOtherTimeTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Question\Contents\AppointmentTime\TimeContent;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Routing\Drivers\Fake\FakeRouting;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ScriptClock;
use Tests\Support\Assistant\TravelScene;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Čas, který Bára nabídla nebo navrhuje, a cesta řemeslníka (#143): volný čas scénáře (tvrzení `slot`) platí, jen dokud
 * sedí cesta, se kterou se počítal, a jiný čas podržení (`suggest_other_time`) musí řemeslník stihnout. „Teď“ je pondělí
 * 9. 11. 2026 10:00, pracovní doba 8–16 včetně cesty, zaměření hodina, cesty podle `TravelScene`.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    GrantedAreas::install(false);
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ScriptClock::pin(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => HoldTurns::repair());

/** @return list<ScriptSlot> volné časy, které má Bára ve scénáři */
function offeredSlots(Appointments $scene): array
{
    return app(Script::class)->for($scene->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-09 10:00'))->slots;
}

/** Zeptá se tvrzení `slot` na čas `$slot`. */
function offeredClaim(Appointments $scene, ScriptSlot $slot, Closure $ask): mixed
{
    $script = app(Script::class)->forClaims($scene->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-09 10:00'));

    return CompanyContext::run($scene->company->id, fn () => $ask(app(SlotClaim::class), ['kind' => 'slot', 'slot_id' => $slot->id], $script));
}

function offeredSupported(Appointments $scene, ScriptSlot $slot): bool
{
    return offeredClaim($scene, $slot, fn (SlotClaim $kind, array $claim, ScriptContent $script) => $kind->support($claim, $script)) !== null;
}

function offeredAdvice(Appointments $scene, ScriptSlot $slot): ?string
{
    return offeredClaim($scene, $slot, fn (SlotClaim $kind, array $claim, ScriptContent $script) => $kind->retryAdvice($claim, $script));
}

/** Zákazník z Prahy má podrženou středu 10:00 a karta k podržení čeká na řemeslníka. */
function heldForTravel(): Appointments
{
    $scene = TravelScene::prague();
    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 10:00'), $scene->jobId));
    Turns::drainEvents();

    return $scene;
}

/** @return list<Proposal> otázky firmy s obsahem `$kind` */
function travelCards(Appointments $scene, string $kind): array
{
    return CompanyContext::run($scene->company->id, fn () => array_values(Proposal::query()->where('type', 'question')->where('payload->kind', $kind)->get()->all()));
}

/** Volání `suggest_other_time` s hodinovým časem od `$time`, který vybral `$chosenBy`. */
function travelSuggestion(string $time, string $chosenBy): Reply
{
    $start = Appointments::at($time);

    return Reply::withToolCall(SuggestOtherTimeTool::NAME, ['parts' => [['starts_at' => $start->toIso8601String(), 'ends_at' => $start->addHour()->toIso8601String()]], 'chosen_by' => $chosenBy], id: 'call_time');
}

it('zákazník řekne adresu v témž tahu: čas ze scénáře neodejde a Bára nabídne čas, který řemeslník stihne', function () {
    $scene = Appointments::scene();
    TravelScene::workshop($scene);
    [$slot] = offeredSlots($scene);
    $model = FakeModel::swap([
        function () use ($scene, $slot): Reply {
            // Scénář tahu už vznikl bez adresy; ta přibyla až teď.
            TravelScene::site($scene, 'place-prague', TravelScene::PRAGUE);

            return ReplyTurns::call('Můžu {claim:1}.', [['kind' => 'slot', 'slot_id' => $slot->id]]);
        },
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-10', 'to' => '2026-11-10'], id: 'call_free'),
        function (): Reply {
            $window = json_decode(RecordingDecision::output('call_free')->text, true, flags: JSON_THROW_ON_ERROR)['body']['windows'][0];

            return ReplyTurns::call('Můžu {claim:1}.', [['kind' => 'free_window', 'window_id' => $window['id'], 'starts_at' => ['2026-11-10T08:30:00+01:00']]], 'call_second');
        },
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room = HoldTurns::room($scene));

    expect($slot->during)->toEqual(Appointments::slot('2026-11-10 08:00'))
        ->and(ReplyTurns::results($model)[0][0])->toContain(SlotClaim::TRAVEL_CHANGED)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Můžu v úterý 10. listopadu v 8:30.']);
});

it('čas ze scénáře platí, dokud se nezmění, z čeho je cesta spočítaná, a na trasy se kvůli tomu nikdo neptá', function (Closure $change, bool $supported) {
    $scene = TravelScene::prague();
    [$slot] = offeredSlots($scene);
    $change($scene);
    $asked = count(app(FakeRouting::class)->matrixQueries());

    expect($slot->during)->toEqual(Appointments::slot('2026-11-10 08:30'))
        ->and(offeredSupported($scene, $slot))->toBe($supported)
        ->and(offeredAdvice($scene, $slot))->toBe(SlotClaim::TRAVEL_CHANGED)
        ->and(app(FakeRouting::class)->matrixQueries())->toHaveCount($asked);
})->with([
    'nic se nezměnilo' => [fn (Appointments $scene) => null, true],
    'přibyl termín týž den; 8:30 je dál volno' => [fn (Appointments $scene) => TravelScene::pilsen($scene, '2026-11-10 10:00'), false],
    'přibyl termín jiný den' => [fn (Appointments $scene) => TravelScene::pilsen($scene, '2026-11-12 10:00'), true],
    'řemeslník vyjíždí odjinud' => [fn (Appointments $scene) => TravelScene::workshop($scene, version: 2, latitude: 49.5), false],
    'zákazník má jinou adresu' => [fn (Appointments $scene) => TravelScene::site($scene, 'place-pilsen', TravelScene::PILSEN), false],
]);

it('čas bez známého místa platí, dokud zákazník místo nemá ověřené', function () {
    $scene = Appointments::scene();
    TravelScene::workshop($scene);
    [$slot] = offeredSlots($scene);
    // Adresa jen zapsaná, neověřená: cestu pořád není k čemu počítat.
    Appointments::ok(Jobs::run($scene->company, new SetJobSite($scene->jobId, 'Někde v Praze')));

    expect(offeredSupported($scene, $slot))->toBeTrue();

    TravelScene::site($scene, 'place-prague', TravelScene::PRAGUE);

    expect(offeredSupported($scene, $slot))->toBeFalse();
});

it('čas, u kterého se cesta nestihla spočítat, platí taky: neznámá cesta ho nevyřadí', function (Closure $trouble, array $times) {
    $scene = TravelScene::prague();
    // V úterý je volno jen do 9:00, druhý čas se proto hledá až v další části dnů.
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-10 09:00+01,2026-11-10 16:00+01)']);
    $trouble();

    $slots = offeredSlots($scene);

    expect(array_map(fn (ScriptSlot $slot): TimeRange => $slot->during, $slots))->toEqual(array_map(Appointments::slot(...), $times))
        ->and(array_map(fn (ScriptSlot $slot): bool => offeredSupported($scene, $slot), $slots))->toBe([true, true]);
})->with([
    'trasy neodpovídají' => [fn () => app(FakeRouting::class)->unavailable(), ['2026-11-10 08:00', '2026-11-11 08:00']],
    'vypršel rozpočet na polohy' => [fn () => config(['routing.travel_lookup_budget' => 0]), ['2026-11-11 08:30', '2026-11-12 08:00']],
]);

it('obsazený čas ze scénáře radu o cestě nedostane', function () {
    $scene = TravelScene::prague();
    [$slot] = offeredSlots($scene);
    TravelScene::pilsen($scene, '2026-11-10 08:30');

    expect(offeredSupported($scene, $slot))->toBeFalse()
        ->and(offeredAdvice($scene, $slot))->toBeNull();
});

it('jiný čas podržení: co nabízí list_free_slots, projde; na co by řemeslník nestihl cestu, Bára na kartu nedá a dostane časy, které stihne', function (string $time, bool $refused, string $windowEnd) {
    $scene = heldForTravel();
    // Do Plzně je to tentokrát dvě hodiny; podržení v 10:00 leží mezi navrhovaným časem a Plzní.
    TravelScene::pilsen($scene, '2026-11-11 11:30', 7200);
    CardAnswers::answer($scene, travelCards($scene, 'appointment_request')[0]->id, ['option' => 'propose']);

    $day = substr($time, 0, 10);
    $model = FollowUpTurns::run(Queue::pushed(RunFollowUpTurn::class)->sole(), [
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => $day, 'to' => $day], id: 'call_free'),
        travelSuggestion($time, SuggestOtherTimeTool::BY_ASSISTANT),
        ReplyTurns::call('Jiný čas ještě ověřuji.'),
        ReplyTurns::checkPasses(),
    ]);

    $window = json_decode(RecordingDecision::output('call_free')->text, true, flags: JSON_THROW_ON_ERROR)['body']['windows'][0];
    $script = app(Script::class)->forClaims($scene->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-09 10:00'));
    $claim = ['kind' => 'free_window', 'window_id' => $window['id'], 'starts_at' => [Appointments::at("{$day} 08:30")->toIso8601String()]];
    $output = RecordingDecision::output('call_time');

    expect([$window['starts_at'], $window['ends_at']])->toBe(["{$day}T08:21:00+01:00", "{$day}T{$windowEnd}:00+01:00"])
        ->and(CompanyContext::run($scene->company->id, fn () => app(FreeWindowClaim::class)->support($claim, $script)))->not->toBeNull()
        ->and($output->text)->toStartWith($refused ? SuggestOtherTimeTool::NO_TRAVEL : SuggestOtherTimeTool::ASKED)
        ->and($output->isError)->toBe($refused)
        ->and($refused ? HoldTurns::freeSlots($output) : [])->toBe($refused ? ['2026-11-10 08:30', '2026-11-11 08:30'] : [])
        ->and(travelCards($scene, 'appointment_time'))->toHaveCount($refused ? 0 : 1)
        ->and(CompanyContext::run($scene->company->id, fn () => Appointment::query()->where('job_id', $scene->jobId)->count()))->toBe(1);
})->with([
    'z dílny by dojel až v 8:21' => ['2026-11-12 08:20', true, '15:30'],
    'z dílny dojede' => ['2026-11-12 08:30', false, '15:30'],
    'do Plzně by na 11:30 nestihl dojet, i když podržení leží mezi nimi' => ['2026-11-11 08:45', true, '09:30'],
    'do Plzně dojede právě včas' => ['2026-11-11 08:30', false, '09:30'],
]);

it('čas, na který řemeslník nestihne cestu: když ho řekl sám, platí a karta ho upozorní; když ho vybrala Bára, neprojde', function (array $answer, string $chosenBy, string $time, string $result, ?bool $warned) {
    $scene = heldForTravel();
    CardAnswers::answer($scene, travelCards($scene, 'appointment_request')[0]->id, $answer);

    FollowUpTurns::run(Queue::pushed(RunFollowUpTurn::class)->sole(), [travelSuggestion($time, $chosenBy), ReplyTurns::call('Jiný čas ještě ověřuji.'), ReplyTurns::checkPasses()]);
    $output = RecordingDecision::output('call_time');
    $cards = travelCards($scene, 'appointment_time');

    expect($output->text)->toStartWith($result)
        // Tah píše zákazníkovi: o cestě se v něm Bára z výsledku nedozví.
        ->and($result === SuggestOtherTimeTool::ASKED && str_contains($output->text, 'cest'))->toBeFalse()
        // Kdo mluvil vlastními slovy a model jeho čas připsal Báře, dostane radu zavolat znovu (rozhodnutí „Můj čas platí“).
        ->and(str_contains($output->text, SuggestOtherTimeTool::SAID_BY_TRADESMAN))->toBe($result === SuggestOtherTimeTool::NO_TRAVEL && isset($answer['text']))
        ->and(array_map(fn (Proposal $card): ?bool => $card->payload['misses_travel'] ?? null, $cards))->toBe($result === SuggestOtherTimeTool::ASKED ? [$warned] : []);
})->with([
    'řekl ho řemeslník' => [['text' => 'Dej mu čtvrtek 8:20.'], SuggestOtherTimeTool::BY_TRADESMAN, '2026-11-12 08:20', SuggestOtherTimeTool::ASKED, true],
    'řekl ho řemeslník a cestu stihne' => [['text' => 'Dej mu čtvrtek 8:30.'], SuggestOtherTimeTool::BY_TRADESMAN, '2026-11-12 08:30', SuggestOtherTimeTool::ASKED, null],
    'řekl jen den, hodinu vybrala Bára' => [['text' => 'Dej mu čtvrtek ráno.'], SuggestOtherTimeTool::BY_ASSISTANT, '2026-11-12 08:20', SuggestOtherTimeTool::NO_TRAVEL, null],
    'jen ťukl na „Jiný čas“, žádný čas neřekl' => [['option' => 'propose'], SuggestOtherTimeTool::BY_TRADESMAN, '2026-11-12 08:20', SuggestOtherTimeTool::NO_TRAVEL, null],
]);

it('řemeslník svůj čas přes upozornění potvrdí: termín se na něj přesune a čeká na zákazníka', function () {
    $scene = heldForTravel();
    CardAnswers::answer($scene, travelCards($scene, 'appointment_request')[0]->id, ['text' => 'Dej mu čtvrtek 8:20.']);
    FollowUpTurns::run(Queue::pushed(RunFollowUpTurn::class)->sole(), [travelSuggestion('2026-11-12 08:20', SuggestOtherTimeTool::BY_TRADESMAN), ReplyTurns::call('Jiný čas ještě ověřuji.'), ReplyTurns::checkPasses()]);
    [$card] = travelCards($scene, 'appointment_time');
    $content = app(TimeContent::class);

    $note = 'Podle výpočtu v tomhle čase nestihneš cestu k zákazníkovi nebo od něj.';
    $push = CompanyContext::run($scene->company->id, fn () => app(QuestionPush::class)->text(new OpenProposal($card, new AnswerOptions([]), [], null, null, null)));

    // Upozorní jen oznámení řemeslníkovi; znění pro kontrolu zprávy zákazníkovi, složku Hlídače i navazující tah o cestě neví.
    expect($push)->toContain($note)->toEndWith('Potvrdíš ho, nebo napíšeš jiný?')
        ->and($content->plainQuestion($card->payload))->not->toBeNull()->not->toContain('cestu')
        ->and($content->relayedQuestion($card->payload))->not->toBeNull()->not->toContain('cestu');

    CardAnswers::answer($scene, $card->id, ['option' => 'confirm']);
    $appointment = $scene->load($card->payload['appointment_id']);

    expect($appointment->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(CompanyContext::run($scene->company->id, fn () => $appointment->facts(Timezone::fromName(Appointments::TIMEZONE))['parts'][0]['starts_at']))->toBe('2026-11-12T08:20:00+01:00');
});

it('čas, který řekl větou v rozhovoru (volba propose a vedle ní jeho slova), platí taky', function () {
    $scene = heldForTravel();
    $said = 'Dej mu čtvrtek 8:20.';
    $request = travelCards($scene, 'appointment_request')[0]->id;
    Appointments::ok(app(Actions::class)->run($scene->assistantFor(), new AnswerCardBySentence($request, ['option' => 'propose'], $said, $said), (string) Str::uuid7()));
    Turns::drainEvents();

    FollowUpTurns::run(Queue::pushed(RunFollowUpTurn::class)->sole(), [travelSuggestion('2026-11-12 08:20', SuggestOtherTimeTool::BY_TRADESMAN), ReplyTurns::call('Jiný čas ještě ověřuji.'), ReplyTurns::checkPasses()]);

    expect(RecordingDecision::output('call_time')->text)->toStartWith(SuggestOtherTimeTool::ASKED)
        ->and(travelCards($scene, 'appointment_time')[0]->payload['misses_travel'] ?? null)->toBeTrue();
});

it('bez platného chosen_by karta nevznikne a model dostane porušení k opravě', function (array $chosenBy) {
    $scene = heldForTravel();
    CardAnswers::answer($scene, travelCards($scene, 'appointment_request')[0]->id, ['text' => 'Dej mu čtvrtek 8:30.']);
    $start = Appointments::at('2026-11-12 08:30');
    $parts = [['starts_at' => $start->toIso8601String(), 'ends_at' => $start->addHour()->toIso8601String()]];

    $model = FollowUpTurns::run(Queue::pushed(RunFollowUpTurn::class)->sole(), [
        Reply::withToolCall(SuggestOtherTimeTool::NAME, ['parts' => $parts, ...$chosenBy], id: 'call_time'),
        ReplyTurns::call('Jiný čas ještě ověřuji.'), ReplyTurns::checkPasses(),
    ]);
    [[$result, $isError]] = ReplyTurns::results($model);

    expect($result)->toStartWith(ToolInputStep::INVALID_INPUT)
        ->and($isError)->toBeTrue()
        ->and(travelCards($scene, 'appointment_time'))->toBe([]);
})->with(['chybí' => [[]], 'neznámá hodnota' => [['chosen_by' => 'customer']]]);
