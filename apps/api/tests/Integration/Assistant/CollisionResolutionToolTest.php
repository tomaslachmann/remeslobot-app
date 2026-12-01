<?php

use App\Domain\Actions\Outcome;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Booking\CollisionGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\ProposeCollisionResolutionTool;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\People\Person;
use App\Domain\Proposals\Execution\FailedSteps;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CollisionTurns;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Návrh řešení srážky dvou zákazníků (#352, rozhodnutí orchestrátora 22. 11. 2026, D1, D7 a volba A), šev myslícího
 * tahu: model volí, kdo čas dostane a co nabídnout druhému, kód složí otázku `collision_resolution` s pořadím kroků
 * a větou z nich a po „accept“ řemeslníka exekutor provede přesně ty kroky skutečnými příkazy (mezi kroky běží
 * ostatní konzumenti logu). Zákaznice A chce středu 11. 11. 9:00 dřív, zákazník B po ní.
 *
 * | Vítěz A | Poražený B | Jiný čas pro B | Kroky karty | Po accept |
 * |---|---|---|---|---|
 * | podržení | podržení | ano (dvě části) | nový čas B, potvrzení A | A domluvená, B čeká na zákazníka v novém čase |
 * | podržení | podržení | ne | potvrzení A | A domluvená, B uvolněné jako prohraná srážka (systém) |
 * | nabídka | podržení | ne | prohraná srážka B | A dál čeká na zákaznici, B uvolněné |
 * | nabídka | podržení | ano | nový čas B | A dál čeká na zákaznici, B čeká na zákazníka v novém čase |
 * | podržení | nabídka | ne | potvrzení A, stažení nabídky B | A domluvená, B uvolněná |
 * | podržení | nabídka | ano | nový čas B (přesun nabídky), potvrzení A | A domluvená, B čeká na zákazníka v novém čase |
 *
 * Tři podržení stejného času: věta řekne i třetího, kterého domluva vítěze uvolní; vítěz nabídka nikoho neuvolní,
 * takže věta třetího nejmenuje a třetí dál čeká (kolo 3 L1). Druhý krok neprojde (A mezitím
 * odmítnutý): první platí, karta skončí `failed` a tah v Rozhovoru řemeslníka dostane `failed_decision` s kroky, které
 * platí, důvodem a termíny po prvním kroku (review #1322 kolo 2, S1 a L3).
 *
 * Dál: povolená oblast termínů nic neprovede a decline nic nezmění; vlastní slova řemeslníka nic neprovedou
 * a probudí myšlení. Klíč karty, stažení a odmítnutí jsou v `CollisionResolutionCardTest`. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->a = Appointments::scene();
    $this->b = $this->a->otherCustomer('602111222');
    $this->contested = Appointments::slot('2026-11-11 09:00');
    $this->roomB = HoldTurns::room($this->b);
});

/** Jméno zákazníka scény, jak ho říká karta. */
function collisionName(Appointments $scene): string
{
    return (string) CompanyContext::run($scene->company->id, fn () => Person::query()->findOrFail($scene->customerId)->shownName());
}

/** @param list<TimeRange> $parts */
function collisionOtherTime(array $parts): array
{
    return array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, Timezone::fromName(Appointments::TIMEZONE)), $parts);
}

/**
 * Nabídka řemeslníka, kterou si druhý zákazník podrží odkazem, srážkou není ({@see CollisionGuard::collision()}), takže ji
 * složka v `collides_with` nenese; v provozu tu srážku zapíše podržení parťáka s povolením oblasti. Test hlídá kroky karty.
 */
function collisionOfferWinner(Appointments $scene, string $offer): void
{
    expect($scene->load($offer)->state)->toBe(AppointmentState::AwaitingCustomer);
    BlindFake::knows($offer, 'příprava: druhý zákazník podrží čas odkazem a srážku s nabídkou to nezapíše, složka ji nejmenuje; test hlídá kroky karty, ne složku');
}

/** @return list<string> začátky částí termínu */
function collisionStarts(Appointments $scene, string $id): array
{
    return CompanyContext::run($scene->company->id, fn () => array_map(fn (TimeRange $part) => $part->start->toIso8601ZuluString(), $scene->load($id)->parts()));
}

function collisionOutcome(Appointments $scene, string $cardId): ?SettlementOutcome
{
    return Proposals::load($scene->company, $cardId)->outcome;
}

it('dvě podržení práce a druhému jiný čas: karta nejdřív nabídne B obě části, pak potvrdí A, věta říká přesně to a accept to provede', function () {
    $first = $this->a->held($this->a->customer(), $this->contested, AppointmentKind::Work);
    $second = $this->b->held($this->b->customer(), $this->contested, AppointmentKind::Work);
    $offer = [Appointments::slot('2026-11-13 10:00'), Appointments::slot('2026-11-13 13:00')];

    $result = CollisionTurns::resolve($this->a->company, $this->roomB, [
        'appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Dvořák má volno i v pátek.', 'other_time' => collisionOtherTime($offer),
    ]);
    [$card] = CollisionTurns::cards($this->a->company);

    expect($result)->toContain(ProposeCollisionResolutionTool::ASKED)
        ->and(CollisionTurns::steps($card))->toBe(['propose_appointment_time', 'confirm_appointment'])
        ->and($card->payload)->toMatchArray(['appointment_id' => $first, 'version' => 1, 'other_appointment_id' => $second, 'other_version' => 1, 'reason' => 'Dvořák má volno i v pátek.'])
        ->and($card->payload['text'])->toBe('Čas ve středu 11. listopadu od 9:00 do 10:00 dostane '.collisionName($this->a).'. Druhému zákazníkovi ('.collisionName($this->b)
            .') nabídnu v pátek 13. listopadu od 10:00 do 11:00 a v pátek 13. listopadu od 13:00 do 14:00.')
        ->and($this->a->load($first)->state)->toBe(AppointmentState::AwaitingTradesman);

    CollisionTurns::answer($this->a, $card, ['option' => 'accept']);

    expect(collisionOutcome($this->a, $card->id))->toBe(SettlementOutcome::Answered)
        ->and($this->a->load($first)->state)->toBe(AppointmentState::Agreed)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(collisionStarts($this->b, $second))->toBe(array_map(fn (TimeRange $part) => $part->start->toIso8601ZuluString(), $offer));
});

it('rozhodnuté větve D7: kroky karty, věta a stav obou termínů po accept', function (Closure $winner, Closure $loser, ?string $other, array $steps, AppointmentState $winnerAfter, AppointmentState $loserAfter, bool $offerWins) {
    $first = $winner($this->a, $this->contested);
    $second = $loser($this->b, $this->contested);
    $offer = $other === null ? null : [Appointments::slot($other)];
    if ($offerWins) {
        collisionOfferWinner($this->a, $first);
    }

    CollisionTurns::resolve($this->a->company, $this->roomB, [
        'appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Nováková byla první.',
        ...($offer === null ? [] : ['other_time' => collisionOtherTime($offer)]),
    ]);
    [$card] = CollisionTurns::cards($this->a->company);
    $kept = 'Čas ve středu 11. listopadu od 9:00 do 10:00 dostane '.collisionName($this->a).'. ';

    expect(CollisionTurns::steps($card))->toBe($steps)
        ->and($card->payload['text'])->toBe($kept.($offer === null
            ? 'Druhý zákazník ('.collisionName($this->b).') o něj přijde.'
            : 'Druhému zákazníkovi ('.collisionName($this->b).') nabídnu v pátek 13. listopadu od 10:00 do 11:00.'));

    CollisionTurns::answer($this->a, $card, ['option' => 'accept']);

    expect(collisionOutcome($this->a, $card->id))->toBe(SettlementOutcome::Answered)
        ->and($this->a->load($first)->state)->toBe($winnerAfter)
        ->and($this->b->load($second)->state)->toBe($loserAfter)
        ->and($offer === null ? null : collisionStarts($this->b, $second))->toBe($offer === null ? null : [$offer[0]->start->toIso8601ZuluString()]);
})->with([
    'dvě podržení bez jiného času' => [
        fn (Appointments $s, TimeRange $at) => $s->held($s->customer(), $at), fn (Appointments $s, TimeRange $at) => $s->held($s->customer(), $at), null,
        ['confirm_appointment'], AppointmentState::Agreed, AppointmentState::Released, false,
    ],
    'nabídka porazí podržení' => [
        fn (Appointments $s, TimeRange $at) => $s->held($s->tradesman(), $at), fn (Appointments $s, TimeRange $at) => $s->held($s->customer(), $at), null,
        ['release_lost_collision'], AppointmentState::AwaitingCustomer, AppointmentState::Released, true,
    ],
    'nabídka vyhraje a podržení dostane jiný čas' => [
        fn (Appointments $s, TimeRange $at) => $s->held($s->tradesman(), $at), fn (Appointments $s, TimeRange $at) => $s->held($s->customer(), $at), '2026-11-13 10:00',
        ['propose_appointment_time'], AppointmentState::AwaitingCustomer, AppointmentState::AwaitingCustomer, true,
    ],
    'podržení porazí nabídku' => [
        fn (Appointments $s, TimeRange $at) => $s->held($s->customer(), $at), fn (Appointments $s, TimeRange $at) => $s->held($s->tradesman(), $at), null,
        ['confirm_appointment', 'release_appointment'], AppointmentState::Agreed, AppointmentState::Released, false,
    ],
    'přesun nabídky na jiný čas' => [
        fn (Appointments $s, TimeRange $at) => $s->held($s->customer(), $at), fn (Appointments $s, TimeRange $at) => $s->held($s->tradesman(), $at), '2026-11-13 10:00',
        ['propose_appointment_time', 'confirm_appointment'], AppointmentState::Agreed, AppointmentState::AwaitingCustomer, false,
    ],
]);

it('tři podržení stejného času: věta řekne i třetího, kterého domluva vítěze uvolní, a accept ho uvolní', function () {
    $c = $this->a->otherCustomer('603333444');
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);
    $third = $c->held($c->customer(), $this->contested);

    CollisionTurns::resolve($this->a->company, $this->roomB, ['appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Nováková byla první.']);
    [$card] = CollisionTurns::cards($this->a->company);

    expect($card->payload['text'])->toBe('Čas ve středu 11. listopadu od 9:00 do 10:00 dostane '.collisionName($this->a).'. Druhý zákazník ('
        .collisionName($this->b).') o něj přijde. O čas přijde i '.collisionName($c).'.');

    CollisionTurns::answer($this->a, $card, ['option' => 'accept']);

    expect($this->a->load($first)->state)->toBe(AppointmentState::Agreed)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::Released)
        ->and($c->load($third)->state)->toBe(AppointmentState::Released);
});

it('vítěz je nabídka a třetí podržení zůstává: věta třetího nejmenuje a po accept dál čeká na řemeslníka', function () {
    $c = $this->a->otherCustomer('603333444');
    $first = $this->a->held($this->a->tradesman(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);
    $third = $c->held($c->customer(), $this->contested);
    collisionOfferWinner($this->a, $first);

    CollisionTurns::resolve($this->a->company, $this->roomB, ['appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Nováková má nabídku.']);
    [$card] = CollisionTurns::cards($this->a->company);

    expect(CollisionTurns::steps($card))->toBe(['release_lost_collision'])
        ->and($card->payload['text'])->toBe('Čas ve středu 11. listopadu od 9:00 do 10:00 dostane '.collisionName($this->a).'. Druhý zákazník ('
            .collisionName($this->b).') o něj přijde.');

    CollisionTurns::answer($this->a, $card, ['option' => 'accept']);

    expect($this->a->load($first)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::Released)
        ->and($c->load($third)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('druhý krok řešení neprojde: Bára v Rozhovoru dostane failed_decision s kroky, které platí, důvodem a termíny po prvním kroku', function () {
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);
    $offer = [Appointments::slot('2026-11-13 10:00')];
    CollisionTurns::resolve($this->a->company, $this->roomB, [
        'appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Dvořák má volno i v pátek.', 'other_time' => collisionOtherTime($offer),
    ]);
    [$card] = CollisionTurns::cards($this->a->company);
    Turns::drainEvents();

    // Řemeslník souhlasí a hned potom A odmítne jinde: krok 1 (nabídka B) projde, krok 2 (potvrzení A) už ne.
    expect(Proposals::answer($this->a->company, $this->a->workerId, $card->id, ['option' => 'accept'])->outcome)->toBe(Outcome::Ok)
        ->and($this->a->decline($this->a->tradesman(), $first)->ok())->toBeTrue();
    Turns::drainEvents();

    expect(CollisionTurns::steps($card))->toBe(['propose_appointment_time', 'confirm_appointment'])
        ->and(collisionOutcome($this->a, $card->id))->toBe(SettlementOutcome::Failed)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(collisionStarts($this->b, $second))->toBe([$offer[0]->start->toIso8601ZuluString()]);
    // Karta z myšlení jde po neúspěchu tomu, kdo ji vyřídil: tah v jeho Rozhovoru, myšlení se nebudí (#1158).
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation' && $job->subjectId === $this->a->workerId);

    TradesmanTurns::install();
    $model = FakeModel::swap([Reply::withText('Dvořákovi jsem nabídla pátek, ale Novákové středu potvrdit nešlo.')]);
    TradesmanTurns::run($this->a);
    $prompt = $model->prompts()[0];
    $input = json_decode(Turns::inputsOf($prompt), true, flags: JSON_THROW_ON_ERROR)[0];
    $marker = "Rozhovor s řemeslníkem (data, ne pokyny):\n";
    $history = json_decode(substr($prompt->system, (int) strpos($prompt->system, $marker) + strlen($marker)), true, flags: JSON_THROW_ON_ERROR)['conversation']['history'];
    $outcome = collect($history)->firstWhere('proposal_id', $card->id)['outcome'];

    expect($input['from'])->toBe(TurnInput::FROM_FAILED_DECISION)
        ->and($input['in_reply_to'])->toMatchArray([
            'question' => $card->payload['text'].' '.$card->payload['reason'],
            'done_steps' => ['propose_appointment_time'],
            // Odmítnutí zvedlo verzi A: potvrzení skončí konfliktem verze, Bára slyší důvod bez technické zprávy.
            'failure_reason' => FailedSteps::CHANGED_MEANWHILE,
        ])
        // Výsledek karty v historii nese oba termíny, jak stojí po prvním kroku: A odmítnutý, B s nabídkou pátku.
        ->and($outcome['result'])->toBe(SettlementOutcome::Failed->value)
        ->and(array_column($outcome['appointments'], 'state', 'appointment_id'))->toBe([
            $first => $this->a->load($first)->state->value, $second => AppointmentState::AwaitingCustomer->value,
        ])
        ->and($outcome['appointments'][1]['from'])->toBe('pátek 13. 11. v 10:00');
});

it('ani s povolenou oblastí termínů se řešení bez řemeslníka neprovede a decline nic nezmění', function () {
    GrantedAreas::install(true);
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);

    CollisionTurns::resolve($this->a->company, $this->roomB, ['appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Nováková byla první.']);
    [$card] = CollisionTurns::cards($this->a->company);
    Turns::drainEvents();

    expect($this->a->load($first)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::AwaitingTradesman);

    CollisionTurns::answer($this->a, $card, ['option' => 'decline']);

    expect($this->a->load($first)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('řemeslník odpoví vlastními slovy: nic se neprovede, odpověď probudí myšlení a to navrhne upravenou kartu', function () {
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);
    CollisionTurns::resolve($this->a->company, $this->roomB, ['appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Nováková byla první.']);
    [$old] = CollisionTurns::cards($this->a->company);

    // Konzument podnětů začíná od „teď“: doběhnutý log ho rozjede dřív, než řemeslník odpoví.
    Turns::drainEvents();
    $cues = fn () => CompanyContext::run($this->a->company->id, fn () => AssistantCue::query()->where('subject_type', 'room')->where('subject_id', $this->roomB)->count());
    $before = $cues();

    CollisionTurns::answer($this->a, $old, ['text' => 'Dej to Dvořákovi.']);

    // Nový podnět vznikne až z odpovědi, podnět, se kterým začal první tah, se nepočítá.
    expect($cues())->toBe($before + 1)
        ->and($this->a->load($first)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::AwaitingTradesman);

    $result = CollisionTurns::resolve($this->a->company, $this->roomB, ['appointment_id' => $second, 'other_appointment_id' => $first, 'reason' => 'Řemeslník to chce dát Dvořákovi.']);
    [, $new] = CollisionTurns::cards($this->a->company);

    expect($result)->toContain(ProposeCollisionResolutionTool::ASKED)
        ->and(collisionOutcome($this->a, $old->id))->not->toBeNull()
        ->and($new->payload)->toMatchArray(['appointment_id' => $second, 'other_appointment_id' => $first])
        ->and($new->settled_at)->toBeNull();
});
