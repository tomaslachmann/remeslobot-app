<?php

use App\Domain\Actions\Outcome;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\CollisionResolution;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\ProposeCollisionResolutionTool;
use App\Domain\Assistant\Tools\TextQuestion\OneCardPerTopic;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Execution\FailedSteps;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Question\Contents\CollisionResolution\CollisionResolutionContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CollisionTurns;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;

/*
 * Karta řešení srážky (#352, review #1322 S1, S2 a L3): k jedné srážce čeká nejvýš jedna karta, ať ji založilo myšlení
 * nad místností kteréhokoli ze zákazníků, i když nese jen jeden z jejích termínů (tři zákazníci, kolo 2 L2), a to i pod
 * zámkem v transakci založení, když se dvě založení potkají souběžně (kolo 3, mutace 19); cizí karta termínu v místnosti
 * ji neblokuje a sama zastaví jinou kartu tématu `work_date` (kolo 2 L4); karta se stáhne, když se změní kterýkoli z jejích
 * dvou termínů nebo když čas vítěze podrží nový zákazník, o kterém věta karty neví (kolo 3 L2); obsah pustí jen kroky,
 * které strany srážky vyrábějí, na termíny karty v její verzi. Řešení, které nejde, kartu nezaloží a model se dozví proč.
 * Jiný čas pro druhého zákazníka ověří kód jako každý čas od Báry (#1709): obsazený čas, den nepřítomnosti, čas před
 * lhůtou ani čas bez napojeného kalendáře kartu nezaloží a obsazení, které přibude mezi kartou a souhlasem, krok odmítne a řemeslník se dozví proč.
 * „Teď“ je pondělí 9. 11. 2026 10:00.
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
    $this->first = $this->a->held($this->a->customer(), $this->contested);
    $this->second = $this->b->held($this->b->customer(), $this->contested);
});

/** Karta „čas dostane A, B o něj přijde“ z myšlení nad místností B. */
function collisionCard(object $test): void
{
    CollisionTurns::resolve($test->a->company, $test->roomB, ['appointment_id' => $test->first, 'other_appointment_id' => $test->second, 'reason' => 'Nováková byla první.']);
}

/** Obsah karty se zadaným příkazem nad termíny scény. */
function collisionPayload(object $test, array $command, array $overrides = []): array
{
    return [
        'kind' => CollisionResolutionContent::NAME, 'text' => 'Čas dostane Nováková.', 'reason' => 'Byla první.',
        'appointment_id' => $test->first, 'version' => 1, 'other_appointment_id' => $test->second, 'other_version' => 1,
        'command' => $command, ...$overrides,
    ];
}

it('myšlení nad místností druhého zákazníka k téže srážce druhou kartu nezaloží a dostane tu čekající', function () {
    collisionCard($this);
    [$card] = CollisionTurns::cards($this->a->company);

    $result = CollisionTurns::resolve($this->a->company, HoldTurns::room($this->a), ['appointment_id' => $this->second, 'other_appointment_id' => $this->first, 'reason' => 'Dvořák spěchá.']);

    expect($result)->toStartWith(sprintf(ProposeCollisionResolutionTool::ALREADY_PROPOSED, $card->id, $card->payload['text']))
        ->and(CollisionTurns::cards($this->a->company))->toHaveCount(1);
});

it('cizí karta termínu v místnosti návrh řešení srážky neblokuje', function () {
    $foreign = Proposals::raise($this->a->company, 'question', ['kind' => 'text', 'text' => 'Kdy přijet k druhé zakázce?', DecisionTopic::FIELD => DecisionTopic::WORK_DATE], $this->roomB);

    collisionCard($this);

    expect($foreign->outcome)->toBe(Outcome::Ok)
        ->and(CollisionTurns::cards($this->a->company))->toHaveCount(1);
});

it('tři zákazníci na jeden čas: karta blokuje i dvojici, ve které je její termín jen druhým termínem srážky', function () {
    $c = $this->a->otherCustomer('603333444');
    $third = $c->held($c->customer(), $this->contested);
    collisionCard($this);
    [$card] = CollisionTurns::cards($this->a->company);
    BlindFake::knows($this->second, 'test posílá schválně dvojici, kterou složka C nejmenuje: událost srážky jmenuje jen první překrytý termín (A), test hlídá, že karta blokuje i dvojici B a C');

    $result = CollisionTurns::resolve($this->a->company, HoldTurns::room($c), ['appointment_id' => $this->second, 'other_appointment_id' => $third, 'reason' => 'Dvořák spěchá.']);

    expect($card->payload['other_appointment_id'])->toBe($this->second)
        ->and($result)->toStartWith(sprintf(ProposeCollisionResolutionTool::ALREADY_PROPOSED, $card->id, $card->payload['text']))
        ->and(CollisionTurns::cards($this->a->company))->toHaveCount(1);
});

it('založení karty čekající kartu ověří znovu v transakci: druhá karta k téže srážce nevznikne ani mimo nástroj', function () {
    collisionCard($this);
    [$card] = CollisionTurns::cards($this->a->company);

    $raised = Proposals::raise($this->a->company, 'question', collisionPayload($this, ['type' => 'confirm_appointment', 'input' => ['appointment_id' => $this->second, 'version' => 1]], [
        'appointment_id' => $this->second, 'other_appointment_id' => $this->first,
    ]), HoldTurns::room($this->a));

    expect($raised->outcome)->toBe(Outcome::Rejected)
        ->and($raised->data['code'] ?? null)->toBe(RaiseProposal::ALREADY_PENDING)
        ->and($raised->data['pending_proposal_id'] ?? null)->toBe($card->id)
        ->and(CollisionTurns::cards($this->a->company))->toHaveCount(1);
});

it('dvě souběžná založení karet k téže srážce z obou místností: jedno projde, druhé po zámku termínů dostane already_pending', function () {
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        // Zámek řádků termínů pustí obě založení až k ověření pod zámkem a tam je zastaví.
        $owner->select('select id from appointments where id in (?, ?) for update', [$this->first, $this->second]);
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'collision_card_test'");
            $result = app(App\Domain\Proposals\Proposals::class)->raise(
                App\Domain\Actions\Actor::assistant($argv[1]), Tests\Support\Proposals::make('question', json_decode($argv[2], true), $argv[3]),
            );
            echo json_encode(['outcome' => $result->outcome->value, 'code' => $result->data['code'] ?? null]);
            PHP;
        foreach ([[$this->first, $this->second, $this->roomB], [$this->second, $this->first, HoldTurns::room($this->a)]] as [$kept, $other, $room]) {
            $payload = collisionPayload($this, ['type' => 'confirm_appointment', 'input' => ['appointment_id' => $kept, 'version' => 1]], ['appointment_id' => $kept, 'other_appointment_id' => $other]);
            $processes[] = AppProcess::start($script, [$this->a->company->id, (string) json_encode($payload), $room]);
        }
        AppProcess::waitUntilBlocked('collision_card_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }

    $results = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $results[] = json_decode($process->getOutput(), true);
    }
    $outcomes = array_column($results, 'outcome');
    sort($outcomes);

    expect($outcomes)->toBe(['ok', 'rejected'])
        ->and(array_values(array_filter(array_column($results, 'code'))))->toBe([RaiseProposal::ALREADY_PENDING])
        ->and(CollisionTurns::cards($this->a->company))->toHaveCount(1);
});

it('odkaz na čekající kartu z myšlení nad druhou místností se k tématu nepočítá: ask_for_decision s work_date otázku položí (review #1343, L2)', function () {
    collisionCard($this);
    $roomA = HoldTurns::room($this->a);

    [$proposed, $asked] = CollisionTurns::calls($this->a->company, $roomA, [
        [ProposeCollisionResolutionTool::NAME, ['appointment_id' => $this->second, 'other_appointment_id' => $this->first, 'reason' => 'Dvořák spěchá.']],
        [AskForDecisionTool::NAME, ['topic_kind' => DecisionTopic::WORK_DATE, 'question' => 'Mám Novákové nabídnout pátek?']],
    ]);

    [$card] = CollisionTurns::cards($this->a->company);

    expect($proposed)->toStartWith(sprintf(ProposeCollisionResolutionTool::ALREADY_PROPOSED, $card->id, $card->payload['text']))
        ->and($asked)->not->toBe(OneCardPerTopic::ASKED_IN_TURN)
        ->and($asked)->toContain(AskForDecisionTool::ASKED)
        ->and(CompanyContext::run($this->a->company->id, fn () => Proposal::query()->where('type', 'question')->where('subject_id', $roomA)->count()))->toBe(1);
});

it('čekající karta srážky je rozhodnutí o termínu: ask_for_decision s work_date v téže místnosti druhou kartu nezaloží', function () {
    collisionCard($this);
    [$card] = CollisionTurns::cards($this->a->company);

    $result = CollisionTurns::call($this->a->company, $this->roomB, AskForDecisionTool::NAME, ['topic_kind' => DecisionTopic::WORK_DATE, 'question' => 'Mám Dvořákovi nabídnout pátek?']);

    expect($result)->toStartWith('K tomuhle tématu už u řemeslníka čeká karta (id '.$card->id)
        ->and(CompanyContext::run($this->a->company->id, fn () => Proposal::query()->where('type', 'question')->count()))->toBe(1);
});

it('karta se stáhne, když se změní kterýkoli z jejích termínů', function (Closure $change) {
    collisionCard($this);
    [$card] = CollisionTurns::cards($this->a->company);

    $change($this);
    Turns::drainEvents();

    expect(Proposals::load($this->a->company, $card->id)->status)->toBe(ProposalStatus::Withdrawn);
})->with([
    'poražený skončí' => [fn (object $t) => Appointments::ok($t->b->decline($t->b->tradesman(), $t->second))],
    'poražený dostane nový čas' => [fn (object $t) => Appointments::ok($t->b->propose($t->b->customer(), $t->second, Appointments::slot('2026-11-13 10:00')))],
    'vítěz dostane nový čas' => [fn (object $t) => Appointments::ok($t->a->propose($t->a->customer(), $t->first, Appointments::slot('2026-11-12 10:00')))],
    'vítěz skončí' => [fn (object $t) => Appointments::ok($t->a->decline($t->a->tradesman(), $t->first))],
    'nové podržení přes čas vítěze' => [function (object $t) {
        $c = $t->a->otherCustomer('603333444');
        $c->held($c->customer(), $t->contested);
    }],
]);

it('podržení, které karta už zná, ani nové podržení mimo čas vítěze kartu nestáhne', function () {
    $c = $this->a->otherCustomer('603333444');
    $c->held($c->customer(), $this->contested);
    collisionCard($this);
    [$card] = CollisionTurns::cards($this->a->company);
    $d = $this->a->otherCustomer('604444555');

    $d->held($d->customer(), Appointments::slot('2026-11-12 13:00'));
    Turns::drainEvents();

    expect(Proposals::load($this->a->company, $card->id)->status)->toBe(ProposalStatus::Pending);
});

it('accept na kartě nad starou verzí termínu skončí failed a nic nezmění', function () {
    // Karta vznikla nad verzí 1, A se mezitím posunul; stažení karty konzumentem ještě neproběhlo.
    Appointments::ok($this->a->propose($this->a->customer(), $this->first, Appointments::slot('2026-11-11 09:30')));
    $moved = [$this->a->load($this->first)->state, $this->a->load($this->first)->version];
    $raised = Proposals::raise($this->a->company, 'question', collisionPayload($this, ['type' => 'confirm_appointment', 'input' => ['appointment_id' => $this->first, 'version' => 1]]), $this->roomB);
    $card = Proposals::load($this->a->company, (string) $raised->data['proposal_id']);

    CollisionTurns::answer($this->a, $card, ['option' => 'accept']);

    expect(Proposals::load($this->a->company, $card->id)->outcome)->toBe(SettlementOutcome::Failed)
        ->and([$this->a->load($this->first)->state, $this->a->load($this->first)->version])->toBe($moved)
        ->and($moved[0])->toBe(AppointmentState::AwaitingTradesman);
});

it('obsah karty pustí jen kroky stran srážky na termíny karty v její verzi', function (Closure $payload) {
    $elsewhere = $this->b->held($this->b->customer(), Appointments::slot('2026-11-12 13:00'));

    $result = Proposals::raise($this->a->company, 'question', $payload($this, $elsewhere), $this->roomB);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe('invalid_payload')
        ->and(CollisionTurns::cards($this->a->company))->toBe([]);
})->with([
    'krok na termín mimo srážku' => [fn (object $t, string $elsewhere) => collisionPayload($t, ['type' => 'confirm_appointment', 'input' => ['appointment_id' => $elsewhere, 'version' => 1]])],
    'příkaz, který strany nevyrábějí' => [fn (object $t) => collisionPayload($t, ['type' => 'decline_appointment', 'input' => ['appointment_id' => $t->first, 'version' => 1]])],
    'krok v jiné verzi než karta' => [fn (object $t) => collisionPayload($t, ['type' => 'confirm_appointment', 'input' => ['appointment_id' => $t->first, 'version' => 2]])],
    'vítěz mimo kartu' => [fn (object $t, string $elsewhere) => collisionPayload($t, ['type' => 'release_lost_collision', 'input' => ['appointment_id' => $t->second, 'version' => 1, 'winner_appointment_id' => $elsewhere]])],
    'stejný termín dvakrát' => [fn (object $t) => collisionPayload($t, ['type' => 'confirm_appointment', 'input' => ['appointment_id' => $t->first, 'version' => 1]], ['other_appointment_id' => $t->first])],
    'druhý krok řetězu mimo srážku' => [fn (object $t, string $elsewhere) => collisionPayload($t, ['type' => 'chain', 'input' => ['steps' => [
        ['type' => 'confirm_appointment', 'input' => ['appointment_id' => $t->first, 'version' => 1]],
        ['type' => 'release_appointment', 'input' => ['appointment_id' => $elsewhere, 'version' => 1]],
    ]]])],
]);

it('řešení, které nejde, kartu nezaloží a model se dozví proč', function (Closure $input, string $reason) {
    $elsewhere = $this->b->held($this->b->customer(), Appointments::slot('2026-11-12 13:00'));

    $result = CollisionTurns::resolve($this->a->company, $this->roomB, $input($this, $elsewhere));

    expect($result)->toStartWith('Nic se nenavrhlo: ')
        ->and($result)->toContain($reason)
        ->and(CollisionTurns::cards($this->a->company))->toBe([]);
})->with([
    'termíny se nekryjí' => [fn (object $t, string $elsewhere) => ['appointment_id' => $t->first, 'other_appointment_id' => $elsewhere, 'reason' => 'Proto.'], 'nekryjí'],
    'stejný termín' => [fn (object $t) => ['appointment_id' => $t->first, 'other_appointment_id' => $t->first, 'reason' => 'Proto.'], 'dvě různá ID'],
    'jméno místo ID' => [fn (object $t) => ['appointment_id' => $t->first, 'other_appointment_id' => 'Dvořák', 'reason' => 'Proto.'], 'dvě různá ID'],
    'nabízený čas drží A' => [fn (object $t) => [
        'appointment_id' => $t->first, 'other_appointment_id' => $t->second, 'reason' => 'Proto.',
        'other_time' => [IsoTimeRange::toFieldsIn($t->contested, Timezone::fromName(Appointments::TIMEZONE))],
    ], 'drží jiný čekající termín'],
    'chybí důvod' => [fn (object $t) => ['appointment_id' => $t->first, 'other_appointment_id' => $t->second, 'reason' => ' '], 'chybí reason'],
    'termín, který už nečeká' => [function (object $t) {
        Appointments::ok($t->a->confirm($t->a->tradesman(), $t->first));
        BlindFake::knows($t->first, 'test chyby: domluvený termín už ve srážce není a složka ho nejmenuje; fake ho posílá schválně a nástroj ho má odmítnout');

        return ['appointment_id' => $t->first, 'other_appointment_id' => $t->second, 'reason' => 'Proto.'];
    }, 'už nečeká'],
    'špatný tvar other_time' => [fn (object $t) => [
        'appointment_id' => $t->first, 'other_appointment_id' => $t->second, 'reason' => 'Proto.', 'other_time' => [['starts_at' => 'pátek dopoledne', 'ends_at' => 'pátek poledne']],
    ], 'other_time potřebuje části'],
    'jiný čas o dvou částech pro zaměření' => [fn (object $t) => [
        'appointment_id' => $t->first, 'other_appointment_id' => $t->second, 'reason' => 'Proto.',
        'other_time' => [IsoTimeRange::toFieldsIn(Appointments::slot('2026-11-13 10:00'), Timezone::fromName(Appointments::TIMEZONE)), IsoTimeRange::toFieldsIn(Appointments::slot('2026-11-13 13:00'), Timezone::fromName(Appointments::TIMEZONE))],
    ], 'Zaměření je jeden úsek v jednom dni.'],
    'jiný čas, kdy má řemeslník obsazeno' => [function (object $t) {
        $t->a->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-13 09:30+01,2026-11-13 11:30+01)']);

        return collisionOffer($t);
    }, sprintf(CollisionResolution::OFFER_REFUSED, 'Ten čas v kalendáři volný není.')],
    'jiný čas ve dni nepřítomnosti' => [function (object $t) {
        $t->a->calendarRow('absences', ['state' => 'active', 'during' => '[2026-11-13,2026-11-14)']);

        return collisionOffer($t);
    }, sprintf(CollisionResolution::OFFER_REFUSED, 'Ten čas v kalendáři volný není.')],
    // Lhůta a čas před sebou platí i pro Hlídače: dnešek, minulý čas ani zítřek, který se nestihne ověřit (review #1943 L3).
    'jiný čas dnes odpoledne' => [fn (object $t) => collisionOffer($t, '2026-11-09 13:00'), 'z kalendáře se nedomlouvá dnešek'],
    'jiný čas, který už minul' => [fn (object $t) => collisionOffer($t, '2026-11-09 08:00'), 'z kalendáře se nedomlouvá dnešek'],
    'jiný čas na zítřek po 16:00' => [function (object $t) {
        $t->travelTo(Appointments::at('2026-11-09 17:00'));

        return collisionOffer($t, '2026-11-10 09:00');
    }, 'Ten čas se už do večera před termínem nestihne ověřit.'],
    'kalendář bez napojeného obsazení' => [function (object $t) {
        app()->offsetUnset(BusyTimeSource::class);

        return collisionOffer($t);
    }, sprintf(CollisionResolution::OFFER_WITHOUT_CALENDAR, 'Kalendář ještě nezná obsazené časy a nepřítomnosti, čas z něj nabídnout nejde. Termín domluví řemeslník.')],
]);

/** Řešení „čas dostane A, B nabídnu `$local`“ (výchozí pátek 13. 11. v 10:00). */
function collisionOffer(object $t, string $local = '2026-11-13 10:00'): array
{
    return [
        'appointment_id' => $t->first, 'other_appointment_id' => $t->second, 'reason' => 'Dvořák má volno i v pátek.',
        'other_time' => [IsoTimeRange::toFieldsIn(Appointments::slot($local), Timezone::fromName(Appointments::TIMEZONE))],
    ];
}

it('jiný čas obsazený mezi kartou a souhlasem: krok se neprovede, karta skončí failed s důvodem a oba termíny čekají dál', function () {
    expect(CollisionTurns::resolve($this->a->company, $this->roomB, collisionOffer($this)))->toContain(ProposeCollisionResolutionTool::ASKED);
    [$card] = CollisionTurns::cards($this->a->company);
    $this->a->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-13 10:00+01,2026-11-13 11:00+01)']);

    CollisionTurns::answer($this->a, $card, ['option' => 'accept']);

    $failure = CompanyContext::run($this->a->company->id, fn () => app(FailedSteps::class)->ofChains([$card->id]))[$card->id] ?? null;
    expect(Proposals::load($this->a->company, $card->id)->outcome)->toBe(SettlementOutcome::Failed)
        ->and($failure)->toBe(['done_steps' => [], 'failure_reason' => 'Ten čas v kalendáři volný není.'])
        ->and($this->a->load($this->first)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($this->b->load($this->second)->state)->toBe(AppointmentState::AwaitingTradesman);
});
