<?php

use App\Domain\Assistant\Context\Dossier\Observations\AppointmentChanges\AppointmentChanges;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Modes\Watcher\Cues\Skipped\SkippedCueCovers;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Proposal;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Subscriptions;

/*
 * Pojistka kódem za myšlení (review #1344 S1, #27 bod 4: „o každé změně push řemeslníkovi“). Změnu termínu řemeslníkovi
 * oznámí myšlení; jen když podnět změny stráž zahodí nebo sloučí do porady, oznámení založí kód stávající cestou s větou
 * z `ChangeNotices` a klíčem z ID události. „Teď“ je pondělí 9. 11. 2026 10:00.
 *
 * | Stav firmy | Změna | Podnět | Oznámení od kódu |
 * |---|---|---|---|
 * | úsporný režim (konec zkušební doby) | zákazník přes odkaz zruší domluvený termín | zahozený | jedno, i po dalším běhu konzumentů; po návratu z úsporného režimu nese řádek složky `tradesman_notified` |
 * | úsporný režim | táž událost `assistant.cue_updated` přijde konzumentovi znovu | zahozený | dál jedno (klíč z ID události) |
 * | úsporný režim | řemeslník zamítne podržení zákazníka (věta pro řemeslníka není) | zahozený | žádné |
 * | úsporný režim ve 23:00 (#2472) | zákazník přes odkaz zruší domluvený termín | v noci čeká, ráno zahozený | v noci žádné, v 6:00 jedno |
 * | tvrdý strop útraty | řemeslník nepotvrdí podržení do lhůty | sloučený do ranní porady | jedno, věta o vypršelém podržení |
 * | tvrdý strop útraty | řemeslník nepotvrdí žádost zákazníka o přesun do lhůty | sloučený do ranní porady | jedno, věta, že platí původní termín |
 * | denní strop tahů firmy | zákazník přes odkaz zruší domluvený termín | sloučený do večerní porady | jedno |
 * | měkký strop útraty | zákazník přes odkaz zruší domluvený termín | odložený do dávky | žádné, rozhodne myšlení |
 * | běžný provoz | zákazník přes odkaz zruší domluvený termín | čeká na tah | žádné, rozhodne myšlení |
 */
uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    $this->cap = new class implements SpendingCap
    {
        public SpendingCapState $state = SpendingCapState::Below;

        public function state(string $companyId): SpendingCapState
        {
            return $this->state;
        }
    };
    app()->instance(SpendingCap::class, $this->cap);
});

/**
 * Zákazník přes odkaz zruší domluvený termín a konzumenti doběhnou dvakrát (opakování nic nezdvojí); `$state` nastaví
 * stav firmy až po domluvě, ať se týká jen zrušení. Vrátí scénu.
 */
function skippedCancellation(Closure $state): Appointments
{
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    app(EventConsumers::class)->run();
    $state($scene);
    Appointments::ok($scene->cancel($scene->customer(), $id));
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    return $scene;
}

/** @return list<string> texty oznámení řemeslníkovi, která založil kód (bez tahu) */
function skippedNotices(Appointments $scene): array
{
    return array_map(fn (Proposal $notice) => $notice->payload['text'], array_values(array_filter($scene->proposals('notice'), fn (Proposal $notice) => $notice->turn_id === null)));
}

/** @return list<string> stavy podnětů z události typu `$type` */
function skippedCueStates(Appointments $scene, string $type): array
{
    return CompanyContext::run($scene->company->id, fn () => AssistantCue::query()
        ->whereIn('source_ref', DB::table('domain_events')->where('type', $type)->selectRaw('id::text'))
        ->get()->map(fn (AssistantCue $cue) => $cue->status->value)->all());
}

function enterReducedMode(Appointments $scene): void
{
    Subscriptions::payments();
    CompanyActions::run($scene->company, SwitchReducedMode::enter(TrialEndReason::NAME));
}

it('úsporný režim zahodí podnět zrušení od zákazníka: řemeslník dostane oznámení od kódu jednou a složka to po návratu ví', function () {
    $scene = skippedCancellation(enterReducedMode(...));
    CompanyActions::run($scene->company, SwitchReducedMode::leave(TrialEndReason::NAME));

    $changes = Dossiers::of($scene->company, CueSubject::ROOM, Dossiers::room($scene->company, $scene->customerId))['observations'][AppointmentChanges::NAME];

    expect(skippedCueStates($scene, 'appointment.cancelled'))->toBe([CueStatus::Dropped->value])
        ->and(skippedNotices($scene))->toBe(['Zákazník zrušil domluvený termín.'])
        ->and(array_map(fn (array $row) => [$row['event'], $row['tradesman_notified'] ?? false], $changes))
        ->toBe([['appointment.requested', false], ['appointment.agreed', false], ['appointment.cancelled', true]]);
});

it('v noci řemeslníka nebudí ani oznámení od kódu: podnět zahodí stráž až ráno a oznámení přijde jednou', function () {
    $scene = skippedCancellation(function (Appointments $scene) {
        enterReducedMode($scene);
        $this->travelTo(Appointments::at('2026-11-09 23:00'));
    });
    $schedule = function (string $at): void {
        $this->travelTo(Appointments::at($at));
        $this->artisan('assistant:cues')->assertSuccessful();
        app(EventConsumers::class)->run();
    };

    $schedule('2026-11-10 05:59');
    expect(skippedCueStates($scene, 'appointment.cancelled'))->toBe([CueStatus::Pending->value])
        ->and(skippedNotices($scene))->toBe([]);

    $schedule('2026-11-10 06:00');
    $schedule('2026-11-10 06:01');
    expect(skippedCueStates($scene, 'appointment.cancelled'))->toBe([CueStatus::Dropped->value])
        ->and(skippedNotices($scene))->toBe(['Zákazník zrušil domluvený termín.']);
});

it('táž událost zahozeného podnětu přijde pojistce znovu: oznámení zůstane jedno', function () {
    $scene = skippedCancellation(enterReducedMode(...));
    CompanyContext::run($scene->company->id, function () {
        $updated = app(EventLog::class)->find((int) DB::table('domain_events')->where('type', 'assistant.cue_updated')->max('seq'));
        app(SkippedCueCovers::class)->handle($updated);
        app(SkippedCueCovers::class)->handle($updated);
    });

    expect(skippedNotices($scene))->toBe(['Zákazník zrušil domluvený termín.']);
});

it('úsporný režim zahodí podnět kroku řemeslníka: věta pro něj není, pojistka nic nezaloží', function () {
    $scene = Appointments::scene();
    $held = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    app(EventConsumers::class)->run();
    enterReducedMode($scene);
    Appointments::ok($scene->decline($scene->tradesman(), $held));
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect(skippedCueStates($scene, 'appointment.released'))->toBe([CueStatus::Dropped->value])
        ->and($scene->proposals('notice'))->toBe([]);
});

it('tvrdý strop útraty sloučí podnět vypršelého podržení do porady: řemeslník dostane oznámení od kódu jednou', function () {
    $scene = Appointments::scene();
    $scene->held($scene->customer(), Appointments::slot('2026-11-12 09:00'));
    app(EventConsumers::class)->run();
    $this->cap->state = SpendingCapState::Hard;
    $this->travelTo(Appointments::at('2026-11-10 12:01'));
    Appointments::timers();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect(skippedCueStates($scene, 'appointment.released'))->toBe([CueStatus::Merged->value])
        ->and(skippedNotices($scene))->toBe(['Podržený termín se uvolnil: lhůta na potvrzení vypršela.']);
});

it('tvrdý strop útraty sloučí podnět nepotvrzené žádosti o přesun: oznámení řekne, že platí původní termín', function () {
    $scene = Appointments::scene();
    $agreed = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->propose($scene->customer(), $agreed, Appointments::slot('2026-11-12 09:00')));
    app(EventConsumers::class)->run();
    $this->cap->state = SpendingCapState::Hard;
    $this->travelTo(Appointments::at('2026-11-10 12:01'));
    Appointments::timers();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect(skippedCueStates($scene, 'appointment.released'))->toBe([CueStatus::Merged->value])
        ->and(skippedNotices($scene))->toBe(['Žádost o přesun vypršela, platí původní termín.'])
        ->and($scene->load($agreed)->state)->toBe(AppointmentState::Agreed);
});

it('denní strop tahů firmy sloučí podnět zrušení do porady: řemeslník dostane oznámení od kódu jednou', function () {
    $scene = skippedCancellation(fn () => Config::set('assistant.cues.company_daily_turns', 0));

    expect(skippedCueStates($scene, 'appointment.cancelled'))->toBe([CueStatus::Merged->value])
        ->and(skippedNotices($scene))->toBe(['Zákazník zrušil domluvený termín.']);
});

it('měkký strop útraty podnět zrušení jen odloží do dávky: kód oznámení nezaloží', function () {
    $scene = skippedCancellation(fn () => $this->cap->state = SpendingCapState::Soft);

    expect(skippedCueStates($scene, 'appointment.cancelled'))->toBe([CueStatus::Pending->value])
        ->and($scene->proposals('notice'))->toBe([]);
});

it('v běžném provozu podnět zrušení čeká na myšlení a kód oznámení nezaloží', function () {
    $scene = skippedCancellation(fn () => null);

    expect(skippedCueStates($scene, 'appointment.cancelled'))->toBe([CueStatus::Pending->value])
        ->and($scene->proposals('notice'))->toBe([]);
});
