<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Appointments\Appointments as DomainAppointments;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\AcceptedTime\AcceptedTimeClaim;
use App\Domain\Assistant\Tools\SuggestOtherTime\SuggestOtherTimeTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Question\Contents\AppointmentTime\TimeContent;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Tvrzení `accepted_time` u nabídky času potvrzeného na kartě (oprava #1073, varianta A (rozšířené `accepted_time`) +
 * strop velikosti schématu; zakladatel: „Řemeslník ho potvrdí nebo opraví na kartě a pak ho Bára zákazníkovi
 * nabídne.“, 9. 11. 2026: „Odpověď odejde rovnou (Recommended)“). Odejde rovnou jen v navazujícím tahu ke kartě
 * s jiným časem, kterou řemeslník potvrdil tlačítkem, a jen s časem z karty; jinak tvrzení oporu nemá, Bára dostane
 * radu, nic s ním neodejde a schválení nevznikne:
 *
 * | Situace | Rada |
 * |---|---|
 * | termín má mezitím jiný čas než karta / jen jiný konec / jinou druhou část | NOT_AGREED |
 * | běžný tah zákazníka (ne navazující) | NOT_AGREED |
 * | karta s časem opravená vlastními slovy | NOT_AGREED |
 * | navazující tah ke kartě jiného druhu (žádost o termín) nad termínem, který čeká na zákazníka | NOT_AGREED |
 * | karta potvrzená, ale ne vyřízená s provedeným příkazem (obrana do hloubky) | NOT_AGREED |
 * | termín mezitím domluvený přes odkaz | OTHER_APPOINTMENT |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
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
    $this->room = HoldTurns::room($this->scene);
});

const OFFER = 'Pan Hájek vám může nabídnout zaměření {claim:1}. Hodí se vám?';
const OFFERED = 'Pan Hájek vám může nabídnout zaměření ve čtvrtek 12. listopadu v 9:00. Hodí se vám?';

/**
 * Zákazník si podrží středu 9:00 (nebo `$slot` druhu `$kind`) a řemeslník ťukne „Jiný čas“; vrátí ID termínu a job
 * navazujícího tahu.
 *
 * @param  TimeRange|list<TimeRange>|null  $slot
 * @return array{string, RunFollowUpTurn}
 */
function otherTimeRequested(mixed $test, TimeRange|array|null $slot = null, string $kind = 'survey'): array
{
    FakeModel::swap([HoldTurns::call(HoldTurns::input($slot ?? Appointments::slot('2026-11-11 09:00'), $test->scene->jobId, kind: $kind)), ReplyTurns::call('Středu 9:00 jsem podržela, ještě ji ověřím.'), ReplyTurns::checkPasses()]);
    Turns::run($test->scene->company, $test->room);
    Turns::drainEvents();
    [$appointment] = HoldTurns::appointments($test->scene);
    CardAnswers::answer($test->scene, offerCards($test, 'appointment_request')[0]->id, ['option' => 'propose']);

    return [$appointment->id, Queue::pushed(RunFollowUpTurn::class)->sole()];
}

/**
 * Bára navrhne čtvrtek 12. 11. 9:00 (nebo `$parts`) a řemeslník na kartě odpoví `$answer`; vrátí job navazujícího tahu.
 *
 * @param  list<TimeRange>|null  $parts
 * @param  array<string, string>  $answer
 */
function offerConfirmed(mixed $test, RunFollowUpTurn $job, ?array $parts = null, array $answer = ['option' => 'confirm']): RunFollowUpTurn
{
    $timezone = Timezone::fromName(Appointments::TIMEZONE);
    $fields = array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), $parts ?? [Appointments::slot('2026-11-12 09:00')]);
    FollowUpTurns::run($job, [Reply::withToolCall(SuggestOtherTimeTool::NAME, ['parts' => $fields, 'chosen_by' => SuggestOtherTimeTool::BY_ASSISTANT], id: 'call_time'), ReplyTurns::call('Jiný čas vám ověřuji.'), ReplyTurns::checkPasses()]);
    Turns::drainEvents();
    CardAnswers::answer($test->scene, offerCards($test, 'appointment_time')[0]->id, $answer);

    return Queue::pushed(RunFollowUpTurn::class)[1];
}

/** @return list<Proposal> otázky firmy s obsahem `$kind` od nejstarší */
function offerCards(mixed $test, string $kind): array
{
    return CompanyContext::run($test->scene->company->id, fn () => array_values(Proposal::query()->where('type', 'question')->where('payload->kind', $kind)->orderBy('created_at')->get()->all()));
}

/** @return int karty ke schválení ve firmě */
function offerApprovals(mixed $test): int
{
    return CompanyContext::run($test->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->count());
}

it('potvrzený čas: podržení se přesune, čeká na zákazníka a Bára mu ho nabídne až po provedení, s `accepted_time` bez druhého schválení', function () {
    [$appointment, $job] = otherTimeRequested($this);
    $next = offerConfirmed($this, $job);
    [$card] = offerCards($this, 'appointment_time');
    $before = FollowUpTurns::outbound($this->scene->company, $this->room);

    $model = FollowUpTurns::run($next, [ReplyTurns::call(OFFER, [['kind' => AcceptedTimeClaim::NAME, 'appointment_id' => $appointment]]), ReplyTurns::checkPasses()]);
    $input = json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true)[0];
    $question = $input['in_reply_to']['question'];
    $words = collect(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]))->firstWhere('kind', 'tradesman_words');

    // Původní čas se uvolnil přesunem téhož termínu: nový termín ani uvolnění nevznikly (rozhodnutí orchestrátora k #1073).
    expect(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(2)
        ->and($next->proposalId)->toBe($card->id)
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toMatchArray(['kind' => AcceptedTimeClaim::NAME, 'job' => 'Koupelna Nováková'])
        ->and($input)->toMatchArray(['body' => 'confirm', 'from' => 'tradesman_answer'])
        ->and(Proposals::load($this->scene->company, $card->id)->outcome)->toBe(SettlementOutcome::Answered)
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(1)
        ->and($this->scene->load($appointment)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(CompanyContext::run($this->scene->company->id, fn () => $this->scene->load($appointment)->startsAt()->equalTo(Appointments::slot('2026-11-12 09:00')->start)))->toBeTrue()
        ->and(array_column($this->scene->events(), 'type'))->not->toContain('appointment.released')
        // Navazující tah ví, že termín ještě domluvený není a jakým tvrzením ho nabídne (review #1389 S2).
        ->and($question)->toContain('2026-11-12T09:00:00+01:00')->toContain("appointment_id {$appointment}")
        ->toContain(AcceptedTimeClaim::NAME)->toContain('domluvený ještě není')
        ->and($words['content']['question'])->toContain('čtvrtek 12. 11. od 9:00 do 10:00')
        ->not->toContain('appointment_id')->not->toContain('2026-11-12T09:00:00+01:00')
        // Původní podržený čas termín po přesunu už nemá; otázka karty ho nese, aby věta o něm oporu měla (#1184).
        ->and($question)->toContain('Místo podrženého času 2026-11-11T09:00:00+01:00 až 2026-11-11T10:00:00+01:00, který ti nevyhovoval')
        ->and($words['content']['question'])->toContain('Místo podrženého času středa 11. 11. od 9:00 do 10:00')
        ->and(FollowUpTurns::outbound($this->scene->company, $this->room))->toBe([...$before, OFFERED])
        ->and(offerApprovals($this))->toBe(0);
});

it('čas řečený po potvrzení jako volný: rada vede na `accepted_time`, ne na druhou kartu; cizí čekající termín dál blokuje (#1184, review #1389 S1)', function () {
    [$appointment, $job] = otherTimeRequested($this);
    $next = offerConfirmed($this, $job);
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

    $model = FollowUpTurns::run($next, [
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-12', 'to' => '2026-11-12'], id: 'call_slots'),
        fn (Prompt $prompt) => ReplyTurns::call('Mám volno {claim:1}.', [['kind' => 'free_window', 'window_id' => $window($prompt), 'starts_at' => ['2026-11-12T09:00:00+01:00']]], 'call_first'),
        ReplyTurns::call(OFFER, [['kind' => AcceptedTimeClaim::NAME, 'appointment_id' => $appointment]], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);
    $windows = json_decode(explode("\n", ReplyTurns::results($model)[0][0])[0], true)['body']['windows'];

    // Okno 10–11 blokuje podržení jiného zákazníka, 9–10 je termín, který se tomuhle zákazníkovi nabízí.
    expect(array_map(fn (array $item) => [$item['starts_at'], $item['ends_at']], $windows))
        ->toBe([['2026-11-12T08:00:00+01:00', '2026-11-12T10:00:00+01:00'], ['2026-11-12T11:00:00+01:00', '2026-11-12T16:00:00+01:00']])
        ->and(ReplyTurns::results($model)[1][0])->toContain($appointment)->toContain(AcceptedTimeClaim::NAME)
        ->and(ReplyTurns::results($model)[1][1])->toBeTrue()
        ->and(FollowUpTurns::outbound($this->scene->company, $this->room))->toContain(OFFERED)
        ->and(offerApprovals($this))->toBe(0);
});

it('accepted_time u nabídky mimo potvrzený čas z karty nemá oporu: rada, nic s ním neodejde a schválení nevznikne', function (Closure $turn, string $advice) {
    $model = $turn($this, fn (string $appointment) => [
        ReplyTurns::call('Pan Hájek vám může nabídnout zaměření {claim:1}.', [['kind' => AcceptedTimeClaim::NAME, 'appointment_id' => $appointment]]),
        ReplyTurns::call('Čas vám ověřuji.', [], 'call_second'),
        ReplyTurns::checkPasses(),
    ]);
    [$text, $isError] = array_slice(ReplyTurns::results($model), -1)[0];

    expect($text)->toContain($advice)
        ->and($isError)->toBeTrue()
        ->and(array_slice($sent = array_column(Turns::outbound($this->scene->company, $this->room), 'body'), -1))->toBe(['Čas vám ověřuji.'])
        ->and(array_filter($sent, fn (string $body) => str_contains($body, 'nabídnout')))->toBe([])
        ->and(offerApprovals($this))->toBe(0);
})->with([
    'termín má mezitím jiný čas než karta' => [fn (mixed $test, Closure $replies) => offerMovedMeanwhile($test, $replies, Appointments::slot('2026-11-13 09:00')), AcceptedTimeClaim::NOT_AGREED],
    'termínu se mezitím změnil jen konec' => [fn (mixed $test, Closure $replies) => offerMovedMeanwhile($test, $replies, Appointments::slot('2026-11-12 09:00', 120)), AcceptedTimeClaim::NOT_AGREED],
    'práce na dvě části: mezitím se změnila jen druhá' => [function (mixed $test, Closure $replies): FakeModel {
        [$appointment, $job] = otherTimeRequested($test, [Appointments::slot('2026-11-11 08:00', 240), Appointments::slot('2026-11-12 08:00', 240)], 'work');
        $next = offerConfirmed($test, $job, [Appointments::slot('2026-11-19 08:00', 240), Appointments::slot('2026-11-20 08:00', 240)]);
        Appointments::ok(app(DomainAppointments::class)->propose($test->scene->tradesman(), $appointment, [Appointments::slot('2026-11-19 08:00', 240), Appointments::slot('2026-11-23 08:00', 240)], 'test:appointment:'.Str::uuid7()));
        Turns::drainEvents();

        return FollowUpTurns::run($next, $replies($appointment));
    }, AcceptedTimeClaim::NOT_AGREED],
    'běžný tah zákazníka' => [function (mixed $test, Closure $replies): FakeModel {
        [$appointment, $job] = otherTimeRequested($test);
        offerConfirmed($test, $job);
        BlindFake::knows($appointment, 'termín z výsledku create_appointment v prvním tahu téže vteřiny (čas testu stojí, paměť nástrojů první tah nepřehraje); test hlídá stav termínu bez potvrzeného času z karty');
        Rooms::sms($test->scene->company, '777123456', 'Tak jak to tedy bude?');
        $model = FakeModel::swap($replies($appointment));
        Turns::run($test->scene->company, $test->room);

        return $model;
    }, AcceptedTimeClaim::NOT_AGREED],
    'karta s časem opravená vlastními slovy' => [function (mixed $test, Closure $replies): FakeModel {
        [$appointment, $job] = otherTimeRequested($test);

        return FollowUpTurns::run(offerConfirmed($test, $job, answer: ['text' => 'Ve čtvrtek nemůžu, dej mu radši pátek.']), $replies($appointment));
    }, AcceptedTimeClaim::NOT_AGREED],
    // Termín čeká na zákazníka a karta na něj míří, chybí jen schopnost karty potvrdit čas (review #1389 L2, S3).
    'navazující tah ke kartě jiného druhu' => [function (mixed $test, Closure $replies): FakeModel {
        [$appointment, $job] = otherTimeRequested($test);
        Appointments::ok($test->scene->propose($test->scene->tradesman(), $appointment, Appointments::slot('2026-11-12 09:00')));
        Turns::drainEvents();
        BlindFake::knows($appointment, 'termín z výsledku create_appointment v prvním tahu téže vteřiny (čas testu stojí, paměť nástrojů první tah nepřehraje); test hlídá stav termínu bez potvrzeného času z karty');

        return FollowUpTurns::run($job, $replies($appointment));
    }, AcceptedTimeClaim::NOT_AGREED],
    // Navazující tah vzniká jen po provedeném příkazu; i kdyby karta mezitím vyřízená s ním nebyla, opora není.
    'karta potvrzená, ale ne vyřízená s provedeným příkazem' => [function (mixed $test, Closure $replies): FakeModel {
        [$appointment, $job] = otherTimeRequested($test);
        $next = offerConfirmed($test, $job);
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $next->proposalId)->update(['outcome' => SettlementOutcome::Failed->value]);

        return FollowUpTurns::run($next, $replies($appointment));
    }, AcceptedTimeClaim::NOT_AGREED],
    'termín mezitím domluvený přes odkaz' => [function (mixed $test, Closure $replies): FakeModel {
        [$appointment, $job] = otherTimeRequested($test);
        $next = offerConfirmed($test, $job);
        Appointments::ok($test->scene->confirm($test->scene->customer(), $appointment));
        Turns::drainEvents();

        return FollowUpTurns::run($next, $replies($appointment));
    }, AcceptedTimeClaim::OTHER_APPOINTMENT],
]);

/** Po potvrzení karty řemeslník termín přesune na `$during` a pak běží navazující tah s odpověďmi `$replies`. */
function offerMovedMeanwhile(mixed $test, Closure $replies, TimeRange $during): FakeModel
{
    [$appointment, $job] = otherTimeRequested($test);
    $next = offerConfirmed($test, $job);
    Appointments::ok($test->scene->propose($test->scene->tradesman(), $appointment, $during));
    Turns::drainEvents();

    return FollowUpTurns::run($next, $replies($appointment));
}

it('karta s časem potvrzuje čas jen tlačítkem: vlastní slova, jiná možnost ani nečitelné části čas nepotvrdí (review #1389 S3)', function (array $payload, array $answer, bool $confirms) {
    $parts = [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']];
    $confirmed = app(TimeContent::class)->confirmedTime([...['kind' => TimeContent::NAME, 'appointment_id' => 'a1', 'version' => 1, 'parts' => $parts, 'held_parts' => $parts], ...$payload], $answer);

    expect($confirmed === null)->toBe(! $confirms)
        ->and($confirmed === null ? null : [$confirmed['appointment_id'], array_map(fn (TimeRange $part) => $part->start->getTimestamp(), $confirmed['parts'])])
        ->toBe($confirms ? ['a1', [Appointments::slot('2026-11-12 09:00')->start->getTimestamp()]] : null);
})->with([
    'potvrzení' => [[], ['option' => 'confirm'], true],
    'vlastní slova' => [[], ['text' => 'Radši pátek.'], false],
    'jiná možnost' => [[], ['option' => 'propose'], false],
    'nečitelné části' => [['parts' => []], ['option' => 'confirm'], false],
]);
