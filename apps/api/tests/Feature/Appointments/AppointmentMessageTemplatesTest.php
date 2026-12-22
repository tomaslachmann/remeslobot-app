<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Appointments\Releases\ApologyTwoSlotsTemplate;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Appointments\Templates\AlternativeTimes;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Appointments\Templates\SlotsMember;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Tests\Support\Appointments;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Users\NamedMembers;

/*
 * Šablony zpráv zákazníkům k termínům (#230, šev 1): myslící tah (#231) pošle zákazníkovi jen
 * šablonu z kódu. Text nese jen pevná slova, hodnoty z tvrzení `appointment` ({@see AppointmentTime})
 * a `slot` ({@see AlternativeTimes}) a zastupovaného člena z persony; pozdrav a oznámení AI přidá
 * převzetí k odeslání. Model se nevolá, kontrola tvrzení neproběhne.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

function pragueTime(string $local): CarbonImmutable
{
    return CarbonImmutable::parse($local, 'Europe/Prague')->utc();
}

/** Termín ve středu 11. 11. v 8:00 s lhůtou na potvrzení ve středu 4. 11. ve 12:00 (časy z databáze jsou v UTC). */
function appointmentClaim(bool $withDeadline = true): AppointmentTime
{
    return AppointmentTime::in(Timezone::fromName('Europe/Prague'), pragueTime('2026-11-11 08:00'), $withDeadline ? pragueTime('2026-11-04 12:00') : null);
}

/** Dva jiné volné časy: čtvrtek 12. 11. v 8:00 a pátek 13. 11. ve 13:00. */
function alternativesClaim(): AlternativeTimes
{
    return AlternativeTimes::in(
        Timezone::fromName('Europe/Prague'),
        new TimeRange(pragueTime('2026-11-12 08:00'), pragueTime('2026-11-12 10:00')),
        new TimeRange(pragueTime('2026-11-13 13:00'), pragueTime('2026-11-13 15:00')),
    );
}

it('ještě ověřuju: začátek termínu, lhůta jako čas, do kdy se Bára ozve, a zastupovaný člen', function () {
    $a = Companies::create('Hájek podlahy');
    $b = Companies::create('Hájek a syn');
    NamedMembers::add($b, 'Petr Hájek', 'male', NamedMembers::HAJEK);
    $template = Outbound::rendered(StillConfirmingTemplate::NAME, appointmentClaim());

    expect($template->text(app(CustomerPersonas::class)->of($a->id)))
        ->toBe('Termín ve středu 11. listopadu v 8:00 pro vás pořád ověřuju s řemeslníkem. Ozvu se vám nejpozději ve středu 4. listopadu ve 12:00.')
        ->and($template->text(app(CustomerPersonas::class)->of($b->id)))
        ->toBe('Termín ve středu 11. listopadu v 8:00 pro vás pořád ověřuju s panem Hájkem. Ozvu se vám nejpozději ve středu 4. listopadu ve 12:00.')
        ->and($template->validUntil()?->equalTo(pragueTime('2026-11-04 12:00')))->toBeTrue()
        ->and($template->sendWindow())->toBe(CompanyWindow::NAME)
        ->and($template->allowedWhenSilent())->toBeFalse();
});

it('ještě ověřuju bez lhůty: Bára čas neslibuje a zpráva platí stále', function () {
    $a = Companies::create('Hájek podlahy');
    $template = Outbound::rendered(StillConfirmingTemplate::NAME, appointmentClaim(withDeadline: false));

    expect($template->text(app(CustomerPersonas::class)->of($a->id)))
        ->toBe('Termín ve středu 11. listopadu v 8:00 pro vás pořád ověřuju s řemeslníkem. Ozvu se vám, jakmile to bude jisté.')
        ->and($template->validUntil())->toBeNull();
});

/** Člen, v jehož kalendáři nabízené časy jsou; do textu nejde. */
function slotsMemberClaim(string $userId = '019a6c1e-7b1e-7000-8000-000000000001'): SlotsMember
{
    return SlotsMember::of($userId);
}

it('omluva se dvěma časy: uvolněný čas a oba nabízené časy z tvrzení, nic nepotvrzuje', function () {
    $a = Companies::create('Hájek podlahy');
    $template = Outbound::rendered(ApologyTwoSlotsTemplate::NAME, alternativesClaim(), appointmentClaim(withDeadline: false), slotsMemberClaim());

    expect($template->text(app(CustomerPersonas::class)->of($a->id)))
        ->toBe('Omlouvám se, termín ve středu 11. listopadu v 8:00 nakonec nevyjde. Můžu vám nabídnout jiný čas: ve čtvrtek 12. listopadu v 8:00, nebo v pátek 13. listopadu ve 13:00. Napište mi, který se vám hodí.')
        ->and($template->validUntil()?->equalTo(pragueTime('2026-11-12 08:00')))->toBeTrue()
        ->and($template->sendWindow())->toBe(CompanyWindow::NAME)
        // Řádek zprávy nese časy i s konci a člena, v jehož kalendáři jsou (přeověření před odesláním, #231).
        ->and($template->references())->toBe(['template' => 'apology_two_slots', 'claims' => [
            ['kind' => 'alternative_times', 'slots' => [
                ['start' => '2026-11-12T08:00:00+01:00', 'end' => '2026-11-12T10:00:00+01:00'],
                ['start' => '2026-11-13T13:00:00+01:00', 'end' => '2026-11-13T15:00:00+01:00'],
            ]],
            ['kind' => 'slots_member', 'user_id' => '019a6c1e-7b1e-7000-8000-000000000001'],
        ]]);
});

it('omluva čte nabízené časy popořadě a platí do dřívějšího, i když přijdou v opačném pořadí', function () {
    $a = Companies::create('Hájek podlahy');
    $later = new TimeRange(pragueTime('2026-11-13 13:00'), pragueTime('2026-11-13 15:00'));
    $earlier = new TimeRange(pragueTime('2026-11-12 08:00'), pragueTime('2026-11-12 10:00'));
    $template = Outbound::rendered(ApologyTwoSlotsTemplate::NAME, AlternativeTimes::in(Timezone::fromName('Europe/Prague'), $later, $earlier), appointmentClaim(), slotsMemberClaim());

    expect($template->text(app(CustomerPersonas::class)->of($a->id)))
        ->toContain('jiný čas: ve čtvrtek 12. listopadu v 8:00, nebo v pátek 13. listopadu ve 13:00.')
        ->and($template->validUntil()?->equalTo(pragueTime('2026-11-12 08:00')))->toBeTrue();
});

it('dva stejné začátky nejsou nabídka dvou časů', function () {
    $slot = new TimeRange(pragueTime('2026-11-12 08:00'), pragueTime('2026-11-12 10:00'));
    $sameStart = new TimeRange(pragueTime('2026-11-12 08:00'), pragueTime('2026-11-12 09:00'));

    expect(fn () => AlternativeTimes::in(Timezone::fromName('Europe/Prague'), $slot, $sameStart))->toThrow(LogicException::class);
});

it('termín den předem: den a čas místo „zítra“, smí i o víkendu, platí do začátku', function () {
    $a = Companies::create('Hájek podlahy');
    $template = Outbound::rendered(TomorrowConfirmTemplate::NAME, appointmentClaim());

    expect($template->text(app(CustomerPersonas::class)->of($a->id)))
        ->toBe('Ve středu 11. listopadu v 8:00 s vámi počítáme. Platí to? Kdyby se něco změnilo, stačí mi napsat.')
        ->and($template->validUntil()?->equalTo(pragueTime('2026-11-11 08:00')))->toBeTrue()
        ->and($template->sendWindow())->toBe(WeekendWindow::NAME);
});

it('připomínka k potvrzení má stálé id confirm_reminder (`room_messages.template`)', function () {
    expect(ReminderTemplate::NAME)->toBe('confirm_reminder')
        ->and(Outbound::rendered('confirm_reminder', appointmentClaim())->references())->toBe(['template' => 'confirm_reminder']);
});

it('šablona termínu odmítne jiná tvrzení, než vyžaduje', function (string $template, Closure $claims) {
    expect(fn () => Outbound::rendered($template, ...$claims()))->toThrow(LogicException::class);
})->with([
    'ještě ověřuju bez termínu' => [StillConfirmingTemplate::NAME, fn () => []],
    'ještě ověřuju s časy navíc' => [StillConfirmingTemplate::NAME, fn () => [appointmentClaim(), alternativesClaim()]],
    'omluva bez nabízených časů' => [ApologyTwoSlotsTemplate::NAME, fn () => [appointmentClaim(), slotsMemberClaim()]],
    'omluva bez uvolněného termínu' => [ApologyTwoSlotsTemplate::NAME, fn () => [alternativesClaim(), slotsMemberClaim()]],
    'omluva bez člena, v jehož kalendáři časy jsou' => [ApologyTwoSlotsTemplate::NAME, fn () => [appointmentClaim(), alternativesClaim()]],
    'omluva s cizím tvrzením' => [ApologyTwoSlotsTemplate::NAME, fn () => [appointmentClaim(), alternativesClaim(), slotsMemberClaim(), new readonly class implements TemplateClaim {}]],
    'den předem bez termínu' => [TomorrowConfirmTemplate::NAME, fn () => []],
]);

it('každá šablona odejde přes hranici s pozdravem a oznámením AI, bez jediného volání modelu', function (string $template, Closure $claims, string $text) {
    $model = FakeModel::swap();
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    // Člen s kalendářem: omluvu se dvěma časy před odesláním přeověří kalendář člena z řádku zprávy (#231).
    $member = Appointments::scene($a)->workerId;

    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], Outbound::rendered($template, ...$claims($member)), InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($a, $message->id))
        ->status->toBe(OutboundStatus::Sent)
        ->ai_disclosure->toBeTrue()
        ->template->toBe($template)
        ->body->toBe("Dobrý den, jsem Bára, AI asistentka řemeslníka. {$text}")
        ->and($model->prompts())->toBe([]);
})->with([
    'confirm_reminder' => [ReminderTemplate::NAME, fn () => [appointmentClaim()], 'Připomínám nabídnutý termín středa 11. 11. v 8:00. Hodí se vám? Potvrďte ho prosím, ať ho můžu držet.'],
    'still_confirming' => [StillConfirmingTemplate::NAME, fn () => [appointmentClaim()], 'Termín ve středu 11. listopadu v 8:00 pro vás pořád ověřuju s řemeslníkem. Ozvu se vám nejpozději ve středu 4. listopadu ve 12:00.'],
    'apology_two_slots' => [ApologyTwoSlotsTemplate::NAME, fn (string $member) => [appointmentClaim(), alternativesClaim(), slotsMemberClaim($member)], 'Omlouvám se, termín ve středu 11. listopadu v 8:00 nakonec nevyjde. Můžu vám nabídnout jiný čas: ve čtvrtek 12. listopadu v 8:00, nebo v pátek 13. listopadu ve 13:00. Napište mi, který se vám hodí.'],
    'tomorrow_confirm' => [TomorrowConfirmTemplate::NAME, fn () => [appointmentClaim()], 'Ve středu 11. listopadu v 8:00 s vámi počítáme. Platí to? Kdyby se něco změnilo, stačí mi napsat.'],
]);
