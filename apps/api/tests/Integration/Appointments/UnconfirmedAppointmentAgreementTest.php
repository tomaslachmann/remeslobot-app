<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Assistant\Context\Dossier\Observations\AppointmentChanges\AppointmentChanges;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Question\Contents\AppointmentUnconfirmed\UnconfirmedContent;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Persona\FixedPersonas;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Rules;

/*
 * Zákazník nepotvrdil termín do lhůty: co dál, řekne dohoda o termínech (#231; zakladatel 23. 12. 2026: „Bára sama podle
 * dohody (Doporučeno)“). Produkční vazba povolení (`AutonomyRules`), konzumenti vidí jen commitnuté události, proto bez
 * obalující transakce. „Teď“ je pondělí 9. 11. 2026 10:00, nabídka na středu 11. 11. 9:00, lhůta úterý 10. 11. 12:00.
 *
 * | situace po lhůtě | výsledek |
 * |---|---|
 * | výchozí dohody nové firmy („jednej sama“) | uvolněný, jedno oznámení, žádná otázka |
 * | „zeptej se“ u toho zákazníka, ve firmě výchozí dohoda | držený, otázka, žádné oznámení |
 * | žádná dohoda | držený, otázka |
 * | výchozí dohody, zákazník „mluvím jen já“ | držený, otázka |
 * | uvolňování vypnuté („Nepotvrzené termíny sama neuvolňuj.“, #2540), i když jinak „termíny sama“ | držený, otázka se `stays_held` |
 * | totéž, „Ještě počkat“ a druhá lhůta uplyne | držený do ručního uvolnění nebo potvrzení, druhá otázka nepřijde |
 * | totéž, termín začne (u přesunu původní) | uvolní ho systém: rezervovat už není co |
 * | „u termínů se ptej“ při zapnutém uvolňování | totéž co vypnuté uvolňování: otázka se `stays_held`, po druhé lhůtě drží |
 * | dohody se změní, než druhá lhůta uplyne | rozhodne stav při jejím uplynutí |
 * | výchozí dohody, přesun domluveného termínu | přesun uvolněný, původní domluvený, oznámení to řekne |
 * | výchozí dohody, zákazník potvrdí, než konzument doběhne | domluvený, nic |
 * | výchozí dohody, řemeslník lhůtu prodlouží, než konzument doběhne | držený, nic (událost patří staré verzi termínu) |
 * | „jednej sama“ | uvolněný, jedno oznámení (jako „dej vědět“) |
 * | mužský asistent | oznámení „uvolnil“ |
 * | dohodu odvolají mezi rozhodnutím a uvolněním | držený, otázka |
 * | složka myšlení po uvolnění | řádek nese `tradesman_notified` |
 * | na časovač přijde řada ve 2:00 | do 5:59 nic, v 6:00 jednou otázka, s dohodou uvolnění a oznámení (#2480) |
 * | na časovač přijde řada ve 2:00 a termín začíná v 5:30 | v 5:30 se uvolní, otázka nepřijde |
 * | pád mezi uvolněním a oznámením | oznámení se dožene, jedno |
 */
uses(CleanDatabase::class);

const RELEASED_UNCONFIRMED = 'zákazník do lhůty nepotvrdil, tak jsem ho uvolnila.';

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    RecordingOutbound::reset();
});

/** Scéna, jejíž firma má výchozí dohody nové firmy, zapsané stejnou akcí jako při registraci. */
function unconfirmedDefaultsScene(): Appointments
{
    $scene = Appointments::scene();
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        Rules::id(CompanyActions::run($scene->company, $agreement, actor: $scene->tradesman()));
    }

    return $scene;
}

/** Lhůta uplynula a časovač zapsal událost; konzumenti ještě neběželi. */
function unconfirmedDeadlinePassed(): void
{
    test()->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    Appointments::timers();
}

/** Konzumenti dvakrát: opakování nic nezdvojí. */
function unconfirmedConsumers(): void
{
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
}

/** @return list<mixed> texty oznámení k termínům */
function unconfirmedNotices(Appointments $scene): array
{
    return array_map(fn (Proposal $notice) => $notice->payload['text'], $scene->proposals('notice'));
}

it('s výchozí dohodou nové firmy Bára termín po lhůtě uvolní a řemeslníkovi to jednou řekne, bez otázky', function () {
    $scene = unconfirmedDefaultsScene();
    People::run($scene->company, new NamePerson($scene->customerId, 'Jana Nováková', ['short_name' => 'Jana', 'initial' => 'J', 'genitive' => 'Jany', 'dative' => 'Janě', 'accusative' => 'Janu', 'instrumental' => 'Janou']));
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    $this->travelTo(Appointments::at('2026-11-10 11:59'));
    Appointments::timers();
    unconfirmedConsumers();
    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);

    unconfirmedDeadlinePassed();
    unconfirmedConsumers();

    expect($scene->load($id)->state)->toBe(AppointmentState::Released)
        ->and($scene->load($id)->end_reason?->value)->toBe('released')
        ->and($scene->proposals('question'))->toBe([])
        ->and(unconfirmedNotices($scene))->toBe(['Termín ve středu 11. listopadu v 9:00 (Jana Nováková) '.RELEASED_UNCONFIRMED])
        ->and(RecordingOutbound::$sent)->toBe([]);

    // Myšlení uvolnění vidí a ví, že řemeslník oznámení už má (review #2270 L1).
    $changes = Dossiers::of($scene->company, CueSubject::ROOM, Dossiers::room($scene->company, $scene->customerId))['observations'][AppointmentChanges::NAME];
    $released = array_values(array_filter($changes, fn (array $row) => $row['event'] === 'appointment.released'));
    expect($released)->toHaveCount(1)
        ->and($released[0]['tradesman_notified'] ?? false)->toBeTrue();
});

it('„jednej sama“ termín uvolní a řekne to stejně; mužský asistent mluví v mužském rodě', function () {
    FixedPersonas::use(new AssistantPersona('Tomáš', AssistantGender::Male, TradesmanAddress::Informal));
    $scene = Appointments::releasing();
    Rules::id(Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']));
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    unconfirmedDeadlinePassed();
    unconfirmedConsumers();

    expect($scene->load($id)->state)->toBe(AppointmentState::Released)
        ->and(unconfirmedNotices($scene))->toHaveCount(1)
        ->and(unconfirmedNotices($scene)[0])->toEndWith('zákazník do lhůty nepotvrdil, tak jsem ho uvolnil.');
});

it('dohodu odvolají mezi rozhodnutím a uvolněním: termín zůstane držený a řemeslník dostane otázku', function () {
    app()->instance(AreaPermissions::class, new class implements AreaPermissions
    {
        private bool $asked = false;

        /** Povolí jen první dotaz (rozhodnutí); při uvolnění už dohoda neplatí. */
        public function granted(Actor $actor, string $type, array $targets, Effect $effect = Effect::Internal): bool
        {
            if ($type !== ReleaseAppointment::class || $this->asked) {
                return false;
            }

            return $this->asked = true;
        }
    });
    $scene = Appointments::releasing();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    unconfirmedDeadlinePassed();
    app(EventConsumers::class)->run();

    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($scene->proposals('question'))->toHaveCount(1)
        ->and(unconfirmedNotices($scene))->toBe([]);
});

it('když uvolnění dohoda nepovolí, termín zůstane držený a řemeslník dostane otázku', function (Closure $scene) {
    /** @var Appointments $scene */
    $scene = $scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    unconfirmedDeadlinePassed();
    unconfirmedConsumers();

    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(array_map(fn (Proposal $question) => $question->payload['kind'], $scene->proposals('question')))->toBe(['appointment_unconfirmed'])
        ->and(unconfirmedNotices($scene))->toBe([]);
})->with([
    'zeptej se u toho zákazníka' => [function () {
        $scene = unconfirmedDefaultsScene();
        Rules::id(Rules::agree($scene->company, 'autonomy', 'person', $scene->customerId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'appointments']));

        return $scene;
    }],
    'žádná dohoda' => [fn () => Appointments::scene()],
    'mluvím jen já' => [function () {
        $scene = unconfirmedDefaultsScene();
        Appointments::ok(CompanyActions::run($scene->company, new SetReplyMode($scene->customerId, ReplyMode::Silent)));

        return $scene;
    }],
]);

it('nepotvrzený přesun Bára uvolní, původní termín zůstane domluvený a oznámení to řekne', function () {
    $scene = unconfirmedDefaultsScene();
    $original = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->tradesman(), $original, Appointments::slot('2026-11-12 10:00'))));
    unconfirmedDeadlinePassed();
    unconfirmedConsumers();

    expect($scene->load($moved)->state)->toBe(AppointmentState::Released)
        ->and($scene->load($original)->state)->toBe(AppointmentState::Agreed)
        ->and(unconfirmedNotices($scene))->toHaveCount(1)
        ->and(unconfirmedNotices($scene)[0])->toStartWith('Termín ve čtvrtek 12. listopadu v 10:00')
        ->toEndWith(RELEASED_UNCONFIRMED.' Původní termín platí dál.');
});

it('zákazník potvrdí dřív, než konzument doběhne: termín platí a nic nevznikne', function () {
    $scene = unconfirmedDefaultsScene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    unconfirmedDeadlinePassed();
    Appointments::ok($scene->confirm($scene->customer(), $id));
    unconfirmedConsumers();

    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and($scene->proposals('question'))->toBe([])
        ->and(unconfirmedNotices($scene))->toBe([]);
});

it('řemeslník lhůtu prodlouží, než konzument doběhne: Bára termín neuvolní a na nic se neptá', function () {
    $scene = unconfirmedDefaultsScene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    unconfirmedDeadlinePassed();
    Appointments::ok($scene->extend($scene->tradesman(), $id));
    unconfirmedConsumers();

    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($scene->proposals('question'))->toBe([])
        ->and(unconfirmedNotices($scene))->toBe([]);
});

it('po pádu mezi uvolněním a oznámením se oznámení dožene', function () {
    $scene = unconfirmedDefaultsScene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    unconfirmedDeadlinePassed();
    // První běh konzumenta termín uvolnil a spadl: v záznamu příkazů je jen uvolnění pod klíčem z ID události.
    $event = CompanyContext::run($scene->company->id, fn () => (string) DB::table('domain_events')->where('type', 'appointment.unconfirmed')->value('id'));
    $released = CompanyActions::run(
        $scene->company,
        new ReleaseAppointment($id, $scene->load($id)->version),
        "appointment:{$id}:release_unconfirmed:{$event}",
        Actor::assistant($scene->company->id)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, $scene->customerId, true)),
    );
    Appointments::ok($released);
    unconfirmedConsumers();

    expect($scene->load($id)->state)->toBe(AppointmentState::Released)
        ->and($scene->proposals('question'))->toBe([])
        ->and(unconfirmedNotices($scene))->toHaveCount(1);
});

it('v noci se řemeslníka na nepotvrzený termín neptá ani mu neoznamuje uvolnění: přijde to jednou v 6:00', function (bool $agreed) {
    $scene = $agreed ? unconfirmedDefaultsScene() : Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    // Plánovač měl od lhůty (úterý 12:00) výpadek; na časovač přijde řada až v noci.
    foreach (['2026-11-11 02:00', '2026-11-11 05:59'] as $night) {
        $this->travelTo(Appointments::at($night));
        Appointments::timers();
        Appointments::timers();
        unconfirmedConsumers();
        expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
            ->and($scene->proposals('question'))->toBe([])
            ->and(unconfirmedNotices($scene))->toBe([]);
    }

    foreach (['2026-11-11 06:00', '2026-11-11 06:01'] as $morning) {
        $this->travelTo(Appointments::at($morning));
        Appointments::timers();
        unconfirmedConsumers();
        expect($scene->load($id)->state)->toBe($agreed ? AppointmentState::Released : AppointmentState::AwaitingCustomer)
            ->and($scene->proposals('question'))->toHaveCount($agreed ? 0 : 1)
            ->and(unconfirmedNotices($scene))->toHaveCount($agreed ? 1 : 0);
    }
})->with(['otázka' => false, 'uvolnění podle dohody' => true]);

it('termín, který začíná dřív než ráno, se uvolní svým začátkem a otázka v noci ani ráno nepřijde', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-13 05:30'));
    foreach (['2026-11-13 02:00', '2026-11-13 05:29', '2026-11-13 05:30', '2026-11-13 06:00'] as $at) {
        $this->travelTo(Appointments::at($at));
        Appointments::timers();
        Appointments::timers();
        unconfirmedConsumers();
        expect($scene->load($id)->state)->toBe($at < '2026-11-13 05:30' ? AppointmentState::AwaitingCustomer : AppointmentState::Released);
    }

    expect($scene->proposals('question'))->toBe([]);
});

/** Scéna s výchozími dohodami, jen uvolňování nepotvrzených termínů je vypnuté (#2540). */
function unconfirmedKeptScene(): Appointments
{
    $scene = unconfirmedDefaultsScene();
    test()->travel(1)->minutes();
    Rules::activity($scene->company, false, 'unconfirmed_appointments');

    return $scene;
}

/** Nabídka na pátek 9:00 po lhůtě, na otázku řemeslník odpoví „Ještě počkat“; nová lhůta je středa 12:00. */
function unconfirmedWaited(Appointments $scene): string
{
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    unconfirmedDeadlinePassed();
    unconfirmedConsumers();
    Proposals::answer($scene->company, $scene->workerId, $scene->proposals('question')[0]->id, ['option' => 'wait']);
    unconfirmedConsumers();
    expect($scene->load($id)->hold_expires_at?->equalTo(Appointments::at('2026-11-11 12:00')))->toBeTrue();

    return $id;
}

/** Časovače a konzumenti v okamžiku `$at` (Praha). */
function unconfirmedAt(string $at): void
{
    test()->travelTo(Appointments::at($at));
    Appointments::timers();
    Appointments::timers();
    unconfirmedConsumers();
}

it('„Nepotvrzené termíny sama neuvolňuj“: i když Bára jinak termíny vyřizuje sama, termín drží a zeptá se', function () {
    $scene = unconfirmedKeptScene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    unconfirmedDeadlinePassed();
    unconfirmedConsumers();

    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(array_map(fn (Proposal $question): array => $question->payload, $scene->proposals('question')))
        ->toEqual([['kind' => 'appointment_unconfirmed', 'appointment_id' => $id, 'version' => $scene->load($id)->version, 'stays_held' => true]])
        ->and((new UnconfirmedContent)->relayedQuestion($scene->proposals('question')[0]->payload))->toEndWith('když zákazník ani pak nepotvrdí, zůstane rezervovaný, dokud ho řemeslník neuvolní.')
        ->and(unconfirmedNotices($scene))->toBe([]);
});

it('„Ještě počkat“ dohodu nezruší: po druhé lhůtě termín drží bez další otázky, dokud ho řemeslník neuvolní nebo zákazník nepotvrdí', function (Closure $end, AppointmentState $state) {
    $scene = unconfirmedKeptScene();
    $id = unconfirmedWaited($scene);

    foreach (['2026-11-11 12:00', '2026-11-13 08:59'] as $at) {
        unconfirmedAt($at);
        expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);
    }
    expect($scene->proposals('question'))->toHaveCount(1)
        ->and(unconfirmedNotices($scene))->toBe([]);

    Appointments::ok($end($scene, $id));
    expect($scene->load($id)->state)->toBe($state);
})->with([
    'řemeslník uvolní' => [fn (Appointments $scene, string $id) => $scene->release($scene->tradesman(), $id), AppointmentState::Released],
    'zákazník potvrdí' => [fn (Appointments $scene, string $id) => $scene->confirm($scene->customer(), $id), AppointmentState::Agreed],
]);

it('termín, který při vypnutém uvolňování začal bez potvrzení, uzavře systém, ať řemeslník odpověděl „Ještě počkat“, nebo ne', function (bool $waited) {
    $scene = unconfirmedKeptScene();
    if ($waited) {
        $id = unconfirmedWaited($scene);
        unconfirmedAt('2026-11-11 12:00');
    } else {
        $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
        unconfirmedAt('2026-11-10 12:00');
    }

    unconfirmedAt('2026-11-13 09:00');

    expect($scene->load($id)->state)->toBe(AppointmentState::Released)
        ->and($scene->load($id)->end_reason?->value)->toBe('unconfirmed');
})->with(['po „Ještě počkat“' => true, 'bez odpovědi' => false]);

/** „U termínů se nejdřív zeptej“, místo dohody o termínech, která už platí. */
function unconfirmedAskFirst(Appointments $scene): void
{
    $ask = fn (?string $instead) => Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'appointments'], supersedes: $instead);
    $agreed = $ask(null);
    Rules::id($agreed->ok() ? $agreed : $ask($agreed->data['conflicting_rule_version_id']));
}

it('o uvolnění po druhé lhůtě rozhodují dohody, které platí v tu chvíli: uvolňování i povolení pro termíny', function (bool $enabled, bool $askFirst, AppointmentState $state) {
    $scene = unconfirmedKeptScene();
    $id = unconfirmedWaited($scene);
    $this->travel(1)->minutes();
    Rules::activity($scene->company, $enabled, 'unconfirmed_appointments');
    ! $askFirst || unconfirmedAskFirst($scene);

    unconfirmedAt('2026-11-11 12:00');

    expect($scene->load($id)->state)->toBe($state);
})->with([
    'zapnuté, termíny sama' => [true, false, AppointmentState::Released],
    'zapnuté, u termínů se ptej' => [true, true, AppointmentState::AwaitingCustomer],
    'vypnuté, termíny sama' => [false, false, AppointmentState::AwaitingCustomer],
]);

it('uvolňování zapnuté a „u termínů se ptej“: karta neslibuje uvolnění a termín po „Ještě počkat“ drží', function () {
    $scene = Appointments::releasing();
    unconfirmedAskFirst($scene);
    $id = unconfirmedWaited($scene);
    expect($scene->proposals('question')[0]->payload['stays_held'] ?? null)->toBeTrue();

    unconfirmedAt('2026-11-11 12:00');

    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($scene->proposals('question'))->toHaveCount(1);
});

it('přesun, který sama uvolnit nesmí, drží do začátku původního termínu; ten zůstane domluvený', function () {
    $scene = unconfirmedKeptScene();
    $original = $scene->agreed(Appointments::slot('2026-11-12 14:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->tradesman(), $original, Appointments::slot('2026-11-13 09:00'))));
    unconfirmedDeadlinePassed();
    unconfirmedConsumers();
    Proposals::answer($scene->company, $scene->workerId, $scene->proposals('question')[0]->id, ['option' => 'wait']);

    foreach (['2026-11-11 12:00', '2026-11-12 13:59'] as $at) {
        unconfirmedAt($at);
        expect($scene->load($moved)->state)->toBe(AppointmentState::AwaitingCustomer);
    }
    unconfirmedAt('2026-11-12 14:00');

    expect($scene->load($moved)->end_reason?->value)->toBe('unconfirmed')
        ->and($scene->load($original)->state)->toBe(AppointmentState::Agreed);
});
