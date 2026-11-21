<?php

use App\Domain\Actions\Outcome;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\ProposeCollisionResolutionTool;
use App\Domain\Assistant\Tools\TextQuestion\OneCardPerTopic;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Question\Contents\CollisionResolution\CollisionResolutionContent;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Návrh řešení srážky dvou zákazníků (#352, rozhodnutí orchestrátora 22. 11. 2026, D1, D7 a volba A), šev myslícího
 * tahu: model volí, kdo čas dostane a co nabídnout druhému, kód složí otázku `collision_resolution` s pořadím kroků
 * a po „accept“ řemeslníka exekutor provede přesně ty kroky. Zákaznice A podržela středu 11. 11. 9:00 dřív,
 * zákazník B totéž po ní.
 *
 * | Situace | Karta | Po odpovědi |
 * |---|---|---|
 * | dvě podržení, B dostane jiný čas | řetěz: nový čas B, potvrzení A | accept: A domluvená, B čeká na zákazníka v novém čase |
 * | dvě podržení, B bez jiného času | potvrzení A | accept: A domluvená, B uvolněné jako prohraná srážka |
 * | A je nabídka řemeslníka, B podržení bez jiného času | uvolnění B jako prohrané srážky | accept: A dál čeká na zákaznici, B uvolněné |
 * | povolená oblast termínů | karta vznikne, nic se neprovede | decline: nic se nezmění |
 * | vlastní slova „Dej to Dvořákovi.“ | — | nic se neprovede, myšlení se probudí a navrhne upravenou kartu |
 * | druhé řešení, když první karta čeká | žádná nová, model dostane čekající kartu | — |
 * | nesrážka, stejné ID, jméno místo ID, nabízený čas drží A, chybí důvod | žádná, chyba pro model | — |
 * | obsah karty s krokem na cizí termín | otázka nevznikne | — |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

const COLLISION_B_PHONE = '602111222';

beforeEach(function () {
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->a = Appointments::scene();
    $this->b = $this->a->otherCustomer(COLLISION_B_PHONE);
    $this->contested = Appointments::slot('2026-11-11 09:00');
    $this->roomB = HoldTurns::room($this->b);
});

/** Myslící tah nad místností B, ve kterém model zavolá nástroj se vstupem `$input`; vrátí výsledek volání pro model. */
function resolveCollision(object $test, array $input): string
{
    CompanyActions::run($test->a->company, new RecordCue('room', $test->roomB, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $test->a->company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(ProposeCollisionResolutionTool::NAME, $input, id: 'call_resolve'), ReplyTurns::silent()]);
    Turns::run($test->a->company, $test->roomB, AssistantMode::Watcher);

    return ReplyTurns::results($model)[0][0];
}

/** @return list<Proposal> karty řešení srážky firmy od nejstarší */
function resolutionCards(object $test): array
{
    return CompanyContext::run($test->a->company->id, fn () => array_values(Proposal::query()->where('type', 'question')
        ->where('payload->kind', CollisionResolutionContent::NAME)->orderBy('created_at')->get()->all()));
}

/** Odpověď řemeslníka na kartu a doběhnutý log (exekutor, podněty). */
function answerResolution(object $test, Proposal $card, array $answer): void
{
    expect(Proposals::answer($test->a->company, $test->a->workerId, $card->id, $answer)->outcome)->toBe(Outcome::Ok);
    Turns::drainEvents();
}

/** @return list<string> kroky příkazu karty */
function resolutionSteps(Proposal $card): array
{
    $command = $card->payload['command'];

    return $command['type'] === ChainCommand::NAME ? array_column($command['input']['steps'], 'type') : [$command['type']];
}

it('dvě podržení a druhému jiný čas: karta nejdřív nabídne B nový čas, pak potvrdí A, a po accept přesně to', function () {
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);
    $friday = Appointments::slot('2026-11-13 10:00');

    $result = resolveCollision($this, [
        'appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Dvořák má volno i v pátek.',
        'other_time' => [IsoTimeRange::toFieldsIn($friday, Timezone::fromName('Europe/Prague'))],
    ]);
    [$card] = resolutionCards($this);

    expect($result)->toContain(ProposeCollisionResolutionTool::ASKED)
        ->and(resolutionSteps($card))->toBe(['propose_appointment_time', 'confirm_appointment'])
        ->and($card->payload)->toMatchArray(['appointment_id' => $first, 'other_appointment_id' => $second])
        ->and($card->payload['text'])->toEndWith('Dvořák má volno i v pátek.')
        ->and($this->a->load($first)->state)->toBe(AppointmentState::AwaitingTradesman);

    answerResolution($this, $card, ['option' => 'accept']);

    expect(Proposals::load($this->a->company, $card->id)->outcome?->value)->toBe('answered')
        ->and($this->a->load($first)->state)->toBe(AppointmentState::Agreed)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(CompanyContext::run($this->a->company->id, fn () => $this->b->load($second)->parts()[0]->start->equalTo($friday->start)))->toBeTrue();
});

it('dvě podržení bez jiného času: jediný krok potvrdí A a B uvolní systém jako prohranou srážku', function () {
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);

    resolveCollision($this, ['appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Nováková byla první.']);
    [$card] = resolutionCards($this);
    expect(resolutionSteps($card))->toBe(['confirm_appointment']);

    answerResolution($this, $card, ['option' => 'accept']);

    expect($this->a->load($first)->state)->toBe(AppointmentState::Agreed)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::Released);
});

it('vítěz je nabídka řemeslníka: bez jiného času se podržení B uvolní jako prohraná srážka a nabídka platí', function () {
    $offer = $this->a->held($this->a->tradesman(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);

    resolveCollision($this, ['appointment_id' => $offer, 'other_appointment_id' => $second, 'reason' => 'Nabídku už má Nováková.']);
    [$card] = resolutionCards($this);
    expect(resolutionSteps($card))->toBe(['release_lost_collision']);

    answerResolution($this, $card, ['option' => 'accept']);

    expect($this->a->load($offer)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::Released);
});

it('ani s povolenou oblastí termínů se řešení bez řemeslníka neprovede a decline nic nezmění', function () {
    GrantedAreas::install(true);
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);

    resolveCollision($this, ['appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Nováková byla první.']);
    [$card] = resolutionCards($this);
    Turns::drainEvents();

    expect($this->a->load($first)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::AwaitingTradesman);

    answerResolution($this, $card, ['option' => 'decline']);

    expect($this->a->load($first)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('řemeslník odpoví vlastními slovy: nic se neprovede, myšlení se probudí a navrhne upravenou kartu', function () {
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);
    resolveCollision($this, ['appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Nováková byla první.']);
    [$old] = resolutionCards($this);

    answerResolution($this, $old, ['text' => 'Dej to Dvořákovi.']);
    $cued = CompanyContext::run($this->a->company->id, fn () => AssistantCue::query()->where('subject_type', 'room')->where('subject_id', $this->roomB)->exists());

    expect($cued)->toBeTrue()
        ->and($this->a->load($first)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($this->b->load($second)->state)->toBe(AppointmentState::AwaitingTradesman);

    $result = resolveCollision($this, ['appointment_id' => $second, 'other_appointment_id' => $first, 'reason' => 'Řemeslník to chce dát Dvořákovi.']);
    [, $new] = resolutionCards($this);

    expect($result)->toContain(ProposeCollisionResolutionTool::ASKED)
        ->and(Proposals::load($this->a->company, $old->id)->settled_at)->not->toBeNull()
        ->and($new->payload)->toMatchArray(['appointment_id' => $second, 'other_appointment_id' => $first])
        ->and($new->settled_at)->toBeNull();
});

it('druhé řešení, dokud první karta čeká, kartu nezaloží a model dostane tu čekající', function () {
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);
    resolveCollision($this, ['appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Nováková byla první.']);
    [$card] = resolutionCards($this);

    $result = resolveCollision($this, ['appointment_id' => $second, 'other_appointment_id' => $first, 'reason' => 'Dvořák spěchá.']);

    expect($result)->toStartWith(sprintf(OneCardPerTopic::ALREADY_DECIDING, $card->id, ': '.$card->payload['text']))
        ->and(resolutionCards($this))->toHaveCount(1);
});

it('řešení, které nejde, kartu nezaloží a model se dozví proč', function (Closure $input) {
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);
    $elsewhere = $this->b->held($this->b->customer(), Appointments::slot('2026-11-12 13:00'));

    $result = resolveCollision($this, $input($first, $second, $elsewhere, $this->contested));

    expect($result)->toStartWith('Nic se nenavrhlo: ')
        ->and(resolutionCards($this))->toBe([]);
})->with([
    'termíny se nekryjí' => [fn (string $first, string $second, string $elsewhere) => ['appointment_id' => $first, 'other_appointment_id' => $elsewhere, 'reason' => 'Proto.']],
    'stejný termín' => [fn (string $first) => ['appointment_id' => $first, 'other_appointment_id' => $first, 'reason' => 'Proto.']],
    'jméno místo ID' => [fn (string $first) => ['appointment_id' => $first, 'other_appointment_id' => 'Dvořák', 'reason' => 'Proto.']],
    'nabízený čas drží A' => [fn (string $first, string $second, string $elsewhere, $contested) => [
        'appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => 'Proto.',
        'other_time' => [IsoTimeRange::toFieldsIn($contested, Timezone::fromName('Europe/Prague'))],
    ]],
    'chybí důvod' => [fn (string $first, string $second) => ['appointment_id' => $first, 'other_appointment_id' => $second, 'reason' => ' ']],
]);

it('karta s krokem na termín mimo srážku nevznikne: řešení mění jen termíny karty', function () {
    $first = $this->a->held($this->a->customer(), $this->contested);
    $second = $this->b->held($this->b->customer(), $this->contested);
    $elsewhere = $this->b->held($this->b->customer(), Appointments::slot('2026-11-12 13:00'));

    $result = Proposals::raise($this->a->company, 'question', [
        'kind' => CollisionResolutionContent::NAME, 'text' => 'Čas dostane Nováková.', 'appointment_id' => $first, 'other_appointment_id' => $second,
        'command' => ['type' => 'confirm_appointment', 'input' => ['appointment_id' => $elsewhere, 'version' => 1]],
    ], $this->roomB);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and(resolutionCards($this))->toBe([]);
});
