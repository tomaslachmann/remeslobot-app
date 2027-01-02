<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Releases\UnconfirmedTwoSlotsTemplate;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Templates\SlotsMember;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReleasedAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\UnconfirmedTwoSlots\UnconfirmedTwoSlotsOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Persona\FixedPersonas;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rules;

/*
 * Nepotvrzený termín očima zákazníka (#231; zakladatel 23. 12. 2026: „Ano, Bára mu napíše a nabídne jiný čas
 * (Doporučeno)“, „Ano, říct předem (Doporučeno)“): lhůta a uvolnění v portálu a zpráva se dvěma jinými časy z myšlení
 * (fake model, skutečná fronta odchozích zpráv). „Teď“ je pondělí 9. 11. 2026 10:00, řemeslník nabídl pátek 13. 11.
 * 8:00, lhůta je úterý 10. 11. 12:00, po „Ještě počkat“ středa 11. 11. 12:00.
 *
 * | Situace | Portál | Zpráva |
 * |---|---|---|
 * | čeká, lhůta běží | „nejpozději v úterý …“ | |
 * | „zeptej se“: čeká i po lhůtě | bez lhůty | |
 * | řemeslník počká | nová lhůta, nejpozději 18:00 den před termínem | |
 * | uvolnila Bára podle dohody | chybělo potvrzení | odejde jednou, časy v řádku zprávy |
 * | uvolnil systém po prodloužené lhůtě | chybělo potvrzení | odejde |
 * | po lhůtě uvolnil řemeslník | chybělo potvrzení | odmítnutá |
 * | před lhůtou uvolnil řemeslník | omluva, i když ji zákazník čte až po lhůtě | odmítnutá |
 * | řemeslník nepotvrdil podržení zákazníka | omluva | odmítnutá |
 * | nepotvrzený přesun, původní termín platí | | odmítnutá |
 * | „mluvím jen já“, zákaz zpráv o termínech | | odmítnutá |
 * | zákazník termín po lhůtě odmítl | dosavadní text | |
 * | zákazník si mezitím vybral jiný čas | | čekající se stáhne, nová se odmítne |
 * | kalendář dva časy nemá | | odmítnutá s radou |
 */
uses(CleanDatabase::class);

const PORTAL_UNCONFIRMED = 'Termín v pátek 13. listopadu od 8:00 do 9:00 jsme uvolnili, protože jsme včas nedostali vaše potvrzení. Vyberte prosím jiný čas.';

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    // Dohoda povoluje uvolnění; šablony termínů povolí až `unconfirmedMessage()`.
    GrantedAreas::install(granted: true, onlyType: ReleaseAppointment::class);
    Outbound::at('2026-11-09 10:00');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Řemeslník nabídl zákazníkovi pátek 13. 11. v 8:00. */
function offeredFriday(Appointments $scene): string
{
    return $scene->held($scene->tradesman(), Appointments::slot('2026-11-13 08:00'));
}

/** Čas `$at`: časovače (připomenutí a uplynutí lhůty) a konzument, který podle dohody termín uvolní, nebo se zeptá. */
function deadlineAt(string $at): void
{
    Outbound::at($at);
    Appointments::timers();
    Appointments::timers();
    app(EventConsumers::class)->run();
}

/** Nabídka, kterou zákazník nepotvrdil a Bára ji po lhůtě podle dohody uvolnila. */
function releasedByAgreement(Appointments $scene): string
{
    $id = offeredFriday($scene);
    deadlineAt('2026-11-10 12:01');
    expect($scene->load($id))->state->toBe(AppointmentState::Released)->end_reason->toBe(EndReason::Released);

    return $id;
}

/** Nabídka po lhůtě, u které se Bára řemeslníka zeptala. */
function askedAfterDeadline(Appointments $scene): string
{
    GrantedAreas::install();
    $id = offeredFriday($scene);
    deadlineAt('2026-11-10 12:01');
    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);

    return $id;
}

/** Nabídka po prodloužené lhůtě, kterou uvolnil systém. */
function releasedAfterExtension(Appointments $scene): string
{
    $id = askedAfterDeadline($scene);
    Appointments::ok($scene->extend($scene->tradesman(), $id));
    // Povolení přijde až po otázce: bez něj by termín po „Ještě počkat“ držel (#2540).
    GrantedAreas::install(granted: true, onlyType: ReleaseAppointment::class);
    deadlineAt('2026-11-11 12:01');
    expect($scene->load($id)->end_reason)->toBe(EndReason::Unconfirmed);

    return $id;
}

function appointmentPortal(Appointments $scene): TestResponse
{
    return test()->get('/p/'.app(PortalLinks::class)->issue($scene->tradesman(), $scene->jobId, $scene->customerId))->assertOk();
}

/** Myslící tah, ve kterém Bára pošle zprávu k termínu `$id`; vrátí výsledek nástroje. */
function unconfirmedMessage(Appointments $scene, string $id): string
{
    GrantedAreas::install(granted: true, onlyType: AppointmentsArea::class);
    WatcherThoughts::cue($scene);
    $call = Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => UnconfirmedTwoSlotsTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $id]]], id: 'call_unconfirmed');
    $model = FakeModel::swap([$call, ReplyTurns::silent()]);
    Turns::run($scene->company, WatcherThoughts::room($scene), AssistantMode::Watcher);

    return count($model->prompts()) > 1 ? ReplyTurns::results($model)[0][0] : SendCustomerTemplateTool::QUEUED;
}

/** @return list<RoomMessage> */
function unconfirmedMessages(Appointments $scene): array
{
    return array_values(array_filter(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)), fn (RoomMessage $message) => $message->template === UnconfirmedTwoSlotsTemplate::NAME));
}

it('portál řekne, dokdy termín potvrdit; po lhůtě ji nejmenuje a po „Ještě počkat“ řekne novou', function () {
    $scene = Appointments::releasing();
    GrantedAreas::install();
    $id = offeredFriday($scene);
    appointmentPortal($scene)->assertSee('Řemeslník navrhuje v pátek 13. listopadu od 8:00 do 9:00. Potvrďte ho prosím nejpozději v úterý 10. listopadu ve 12:00, nebo vyberte jiný čas.');

    // Lhůta uplynula přesně teď, časovač ještě neběžel.
    Outbound::at('2026-11-10 12:00');
    appointmentPortal($scene)->assertSee('Potvrďte ho prosím, nebo vyberte jiný čas.')->assertDontSee('nejpozději');
    deadlineAt('2026-11-10 12:01');
    appointmentPortal($scene)->assertSee(['Potvrďte ho prosím, nebo vyberte jiný čas.', 'Potvrdit termín'])->assertDontSee('nejpozději');

    Appointments::ok($scene->extend($scene->tradesman(), $id));
    appointmentPortal($scene)->assertSee('Potvrďte ho prosím nejpozději ve středu 11. listopadu ve 12:00, nebo vyberte jiný čas.');
});

it('po „Ještě počkat“ u zítřejšího termínu portál řekne 18:00 den předem a termín se v tu dobu uvolní', function () {
    $scene = Appointments::releasing();
    GrantedAreas::install();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 08:00'));
    deadlineAt('2026-11-10 12:01');
    Appointments::ok($scene->extend($scene->tradesman(), $id));
    appointmentPortal($scene)->assertSee('Potvrďte ho prosím nejpozději v úterý 10. listopadu v 18:00, nebo vyberte jiný čas.');

    GrantedAreas::install(granted: true, onlyType: ReleaseAppointment::class);
    deadlineAt('2026-11-10 18:00');

    expect($scene->load($id))->state->toBe(AppointmentState::Released)->end_reason->toBe(EndReason::Unconfirmed);
    appointmentPortal($scene)->assertSee(['Termín se uvolnil', 'protože jsme včas nedostali vaše potvrzení']);
});

it('portál po uvolnění řekne, že chybělo potvrzení, ať termín uvolnil kdokoli', function (Closure $release) {
    $scene = Appointments::releasing();
    $release($scene);

    appointmentPortal($scene)->assertSee(['Termín se uvolnil', PORTAL_UNCONFIRMED, 'Volné časy'])->assertDontSee(['Omlouváme se', 'nevyšel']);
})->with([
    'Bára podle dohody' => [fn (Appointments $scene) => releasedByAgreement($scene)],
    'systém po prodloužené lhůtě' => [fn (Appointments $scene) => releasedAfterExtension($scene)],
    'řemeslník na otázku' => [fn (Appointments $scene) => Appointments::ok($scene->release($scene->tradesman(), askedAfterDeadline($scene)))],
]);

it('portál se omluví za termín, který skončil jinak než chybějícím potvrzením zákazníka', function (Closure $release) {
    $scene = Appointments::releasing();
    $release($scene);
    // Zákazník stránku otevře až po lhůtě: důvod se tím nemění.
    deadlineAt('2026-11-10 12:01');

    appointmentPortal($scene)->assertSee('nevyšel. Omlouváme se.')->assertDontSee('včas nedostali');
})->with([
    'řemeslník svou nabídku před lhůtou uvolnil' => [fn (Appointments $scene) => Appointments::ok($scene->release($scene->tradesman(), offeredFriday($scene)))],
    'řemeslník nepotvrdil podržení zákazníka' => [fn (Appointments $scene) => $scene->held($scene->customer(), Appointments::slot('2026-11-13 08:00'))],
    'zákazník termín po lhůtě odmítl' => [fn (Appointments $scene) => Appointments::ok($scene->decline($scene->customer(), askedAfterDeadline($scene)))],
]);

it('po uvolnění Bára zákazníkovi jednou napíše a nabídne dva jiné časy z kalendáře', function (Closure $release, string $at, string $offer) {
    $scene = Appointments::releasing();
    $id = $release($scene);

    unconfirmedMessage($scene, $id);
    [$queued] = unconfirmedMessages($scene);
    Outbound::dispatch($at);

    expect(Outbound::message($scene->company, $queued->id))
        ->status->toBe(OutboundStatus::Sent)
        ->body->toEndWith("Termín v pátek 13. listopadu v 8:00 jsem uvolnila, protože mi včas nepřišlo vaše potvrzení. Můžu vám nabídnout jiný čas: {$offer}. Napište mi, který se vám hodí.")
        ->and(AppointmentMessageKey::releasedOf((string) $queued->idempotency_key))->toBe(Str::lower($id))
        // Časy a člena přeověří před odesláním `SlotsStillFreeRecheck`.
        ->and(array_column($queued->claims ?? [], 'kind'))->toBe(['alternative_times', SlotsMember::KIND]);

    // Den nato: pojistka „jednou za den“ už neplatí, druhou zprávu o témž termínu zastaví nabídka.
    Outbound::at('2026-11-12 10:00');
    expect(unconfirmedMessage($scene, $id))->toContain(sprintf(ReleasedAppointment::ALREADY, $id))
        ->and(unconfirmedMessages($scene))->toHaveCount(1);
})->with([
    'Bára podle dohody' => [fn (Appointments $scene) => releasedByAgreement($scene), '2026-11-10 12:02', 've středu 11. listopadu v 8:00, nebo ve čtvrtek 12. listopadu v 8:00'],
    'systém po prodloužené lhůtě' => [fn (Appointments $scene) => releasedAfterExtension($scene), '2026-11-11 12:02', 've čtvrtek 12. listopadu v 8:00, nebo v pondělí 16. listopadu v 8:00'],
]);

it('mužský asistent píše v mužském rodě', function () {
    FixedPersonas::use(new AssistantPersona('Tomáš', AssistantGender::Male, TradesmanAddress::Informal));
    $scene = Appointments::releasing();
    unconfirmedMessage($scene, releasedByAgreement($scene));

    expect(unconfirmedMessages($scene)[0]->body)->toContain('v 8:00 jsem uvolnil, protože');
});

it('zprávu nedostane zákazník, jehož termín skončil jinak než uplynutím lhůty bez řemeslníka', function (Closure $release) {
    $scene = Appointments::releasing();
    $id = $release($scene);

    expect(unconfirmedMessage($scene, $id))->toContain(sprintf(ReleasedAppointment::NOT_UNCONFIRMED, $id))
        ->and(unconfirmedMessages($scene))->toBe([]);
})->with([
    'řemeslník uvolnil před lhůtou' => [function (Appointments $scene): string {
        $id = offeredFriday($scene);
        Appointments::ok($scene->release($scene->tradesman(), $id));

        return $id;
    }],
    'řemeslník uvolnil na otázku po lhůtě' => [function (Appointments $scene): string {
        $id = askedAfterDeadline($scene);
        Appointments::ok($scene->release($scene->tradesman(), $id));

        return $id;
    }],
    'řemeslník nepotvrdil podržení zákazníka' => [function (Appointments $scene): string {
        $id = $scene->held($scene->customer(), Appointments::slot('2026-11-13 08:00'));
        deadlineAt('2026-11-10 12:01');

        return $id;
    }],
    'nepotvrzený přesun, původní termín platí' => [function (Appointments $scene): string {
        $agreed = $scene->agreed(Appointments::slot('2026-11-12 09:00'));
        $id = Appointments::id(Appointments::ok($scene->propose($scene->tradesman(), $agreed, Appointments::slot('2026-11-13 08:00'))));
        deadlineAt('2026-11-10 12:01');
        expect($scene->load($id)->state)->toBe(AppointmentState::Released);

        return $id;
    }],
    'termín pořád čeká' => [fn (Appointments $scene): string => askedAfterDeadline($scene)],
]);

it('dohoda, která Báře psát zakazuje, zprávu zastaví', function (Closure $forbid, string $refusal) {
    $scene = Appointments::releasing();
    $id = releasedByAgreement($scene);
    $forbid($scene);

    expect(unconfirmedMessage($scene, $id))->toStartWith($refusal)
        ->and(unconfirmedMessages($scene))->toBe([]);
})->with([
    'mluvím jen já' => [fn (Appointments $scene) => Outbound::silent($scene->company, $scene->customerId), TemplateGuards::SILENT],
    'zákaz zahajovat zprávy o termínech' => [
        fn (Appointments $scene) => Rules::id(Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true, 'topic' => 'appointments'])),
        Str::before(TemplateGuards::AGREEMENT, '%s'),
    ],
]);

it('když dva jiné časy v kalendáři nejsou, zpráva neodejde a Bára dostane radu, ať se zákazníka zeptá', function () {
    $scene = Appointments::releasing();
    $id = releasedByAgreement($scene);
    $scene->calendarRow('absences', ['state' => 'active', 'during' => '[2026-11-12,2026-12-01)']);

    expect(unconfirmedMessage($scene, $id))->toContain(sprintf(UnconfirmedTwoSlotsOffer::NO_SLOTS, $id))
        ->and(unconfirmedMessages($scene))->toBe([]);
});

it('zákazník si mezitím vybral jiný čas: čekající zpráva se stáhne a další nevznikne', function () {
    $scene = Appointments::releasing();
    $id = releasedByAgreement($scene);
    // Večer zpráva čeká na okno a zákazník si v portálu vybere čas, který mu nenabízí: nabízené zůstávají volné.
    Outbound::at('2026-11-10 21:30');
    unconfirmedMessage($scene, $id);
    [$waiting] = unconfirmedMessages($scene);
    $scene->held($scene->customer(), Appointments::slot('2026-11-18 10:00'));
    Outbound::dispatch('2026-11-11 09:00');

    expect(Outbound::message($scene->company, $waiting->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('offered_slots_taken')
        ->and(unconfirmedMessage($scene, $id))->toContain(sprintf(ReleasedAppointment::NEWER_TIME, $id))
        ->and(unconfirmedMessages($scene))->toHaveCount(1);
});
