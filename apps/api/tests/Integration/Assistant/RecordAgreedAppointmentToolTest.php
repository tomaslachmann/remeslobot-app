<?php

use App\Domain\Ai\Reply;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\AgreedParts;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Rooms;

/*
 * Termín domluvený mimo aplikaci z věty řemeslníka (#1599, story #1597 UC-2b): Bára ho zapíše rovnou jako domluvený
 * nástrojem `record_agreed_appointment` nad akcí #1598, zákazník nic nedostane. Kdo, kdy, druh a že je to domluvené,
 * pozná model (tady fake); kód hlídá jeho slova z tahu, zakázku ve firmě, tvar času a co hlídá akce. Přes šev: tah
 * řemeslníka s fake modelem a konzumenti událostí. Scéna má pracovní dobu Po–Pá 8–16 a zaměření na hodinu; „teď“ je
 * pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
    Turns::drainEvents();
    BlindFake::knows($this->scene->jobId, 'zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');
});

/**
 * Volání nástroje se zakázkou scény; `$parts` jsou [den, od, do].
 *
 * @param  list<array{0: string, 1: ?string, 2: ?string}>  $parts
 * @param  array<string, mixed>  $extra
 */
function agreedToolCall(mixed $test, string $said, ?string $kind, array $parts, array $extra = [], string $id = 'call_agreed'): Reply
{
    $days = array_map(fn (array $part) => ['date' => $part[0], 'from_time' => $part[1], 'to_time' => $part[2]], $parts);

    return Reply::withToolCall(RecordAgreedAppointmentTool::NAME, ['said' => $said, 'job_id' => $test->scene->jobId, ...($kind === null ? [] : ['kind' => $kind]), ...($parts === [] ? [] : ['parts' => $days]), ...$extra], id: $id);
}

/** Řemeslník napíše `$text`, Bára zavolá `$call` a krátce odpoví. Vrátí první řádek výsledku nástroje a jestli je to chyba. */
function agreedToolTurn(mixed $test, string $text, Reply $call): array
{
    $model = TradesmanTurns::ask($test->scene, $text, [$call, Reply::withText('Hotovo.')]);
    [[$result, $error]] = ReplyTurns::results($model);
    Turns::drainEvents();

    // Za prázdným řádkem může přijít řádek o zbylých voláních; test čte jen výsledek nástroje.
    return [explode("\n\n", $result)[0], $error];
}

/** @return list<array{0: AppointmentState, 1: list<array{starts_at: string, ends_at: string}>}> termíny zakázky scény: stav a části v pásmu firmy */
function agreedToolAppointments(mixed $test): array
{
    $timezone = Timezone::fromName(Appointments::TIMEZONE);

    return CompanyContext::run($test->scene->company->id, fn () => array_map(
        fn (Appointment $appointment) => [$appointment->state, array_map(fn ($part) => IsoTimeRange::toFieldsIn($part, $timezone), $appointment->parts())],
        Appointment::query()->where('job_id', $test->scene->jobId)->orderBy('created_at')->get()->all(),
    ));
}

it('„s Horákovou domluveno pondělí až středa“: práce na tři dny v pracovní době, domluvená, zákazník nic nedostane', function () {
    // Týden po 17. 11. (státní svátek bez pracovní doby).
    $outbound = TradesmanTurns::outbound($this->scene->company);
    $call = agreedToolCall($this, 'domluveno pondělí až středa', 'work', [['2026-11-23', null, null], ['2026-11-24', null, null], ['2026-11-25', null, null]]);

    [$result, $error] = agreedToolTurn($this, 'S Horákovou domluveno pondělí až středa.', $call);

    expect($error)->toBeFalse()
        ->and($result)->toStartWith(explode('%s', RecordAgreedAppointmentTool::RECORDED)[0])
        // Zakladatel 4. 12. 2026 k #1598: připomínka den předem se posílá i tady, výsledek nesmí tvrdit „nic“.
        ->and($result)->toContain('den předem mu může přijít připomenutí')->toContain('jde vrátit')
        ->and(agreedToolAppointments($this))->toBe([[AppointmentState::Agreed, [
            ['starts_at' => '2026-11-23T08:00:00+01:00', 'ends_at' => '2026-11-23T16:00:00+01:00'],
            ['starts_at' => '2026-11-24T08:00:00+01:00', 'ends_at' => '2026-11-24T16:00:00+01:00'],
            ['starts_at' => '2026-11-25T08:00:00+01:00', 'ends_at' => '2026-11-25T16:00:00+01:00'],
        ]]])
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe($outbound);
});

it('„od pondělí 7:00 do středy“: první den od začátku do konce pracovní doby, další dny celá pracovní doba', function () {
    $call = agreedToolCall($this, 'domluveno od pondělí', 'work', [['2026-11-23', '07:00', null], ['2026-11-24', null, null], ['2026-11-25', null, null]]);

    [, $error] = agreedToolTurn($this, 'S Horákovou domluveno od pondělí 7:00 do středy.', $call);

    expect($error)->toBeFalse()
        ->and(agreedToolAppointments($this))->toBe([[AppointmentState::Agreed, [
            ['starts_at' => '2026-11-23T07:00:00+01:00', 'ends_at' => '2026-11-23T16:00:00+01:00'],
            ['starts_at' => '2026-11-24T08:00:00+01:00', 'ends_at' => '2026-11-24T16:00:00+01:00'],
            ['starts_at' => '2026-11-25T08:00:00+01:00', 'ends_at' => '2026-11-25T16:00:00+01:00'],
        ]]]);
});

it('vícedenní práce: prostřední den jen se začátkem trvá do konce pracovní doby', function () {
    $call = agreedToolCall($this, 'domluveno', 'work', [['2026-11-23', null, null], ['2026-11-24', '10:00', null], ['2026-11-25', null, null]]);

    [, $error] = agreedToolTurn($this, 'S Horákovou domluveno pondělí, úterý od desíti a středa.', $call);

    expect($error)->toBeFalse()
        ->and(agreedToolAppointments($this)[0][1][1])->toBe(['starts_at' => '2026-11-24T10:00:00+01:00', 'ends_at' => '2026-11-24T16:00:00+01:00']);
});

it('vícedenní práce: první den začíná až po konci pracovní doby, nic se nezapíše a Bára se zeptá na konec toho dne', function () {
    $call = agreedToolCall($this, 'domluveno', 'work', [['2026-11-23', '17:00', null], ['2026-11-24', null, null]]);

    [$result, $error] = agreedToolTurn($this, 'S Horákovou domluveno od pondělí 17:00 do úterý.', $call);

    expect([$result, $error])->toBe([sprintf(AgreedParts::AFTER_WORKING_DAY, '2026-11-23'), true])
        ->and(agreedToolAppointments($this))->toBe([]);
});

it('dva různé časy téže zakázky a druhu v jedné zprávě jsou dva domluvené termíny', function () {
    $first = agreedToolCall($this, 'domluveno', 'survey', [['2026-11-11', '09:00', null]]);
    $second = agreedToolCall($this, 'domluveno', 'survey', [['2026-11-12', '09:00', null]], id: 'call_second');
    $model = TradesmanTurns::ask($this->scene, 'S Novákem domluveno zaměření ve středu i ve čtvrtek v devět.', [$first, $second, Reply::withText('Hotovo.')]);
    $results = ReplyTurns::results($model);
    Turns::drainEvents();

    expect($results[1][0])->toStartWith(explode('%s', RecordAgreedAppointmentTool::RECORDED)[0])
        ->and(collect(agreedToolAppointments($this))->map(fn (array $appointment) => [$appointment[0], $appointment[1][0]['starts_at']])->sortBy(1)->values()->all())->toBe([
            [AppointmentState::Agreed, '2026-11-11T09:00:00+01:00'],
            [AppointmentState::Agreed, '2026-11-12T09:00:00+01:00'],
        ]);
});

it('firma bez nastavené pracovní doby: den bez času se nezapíše a Bára se zeptá na čas od–do', function () {
    // Firma, řemeslník a zákazník se zakázkou jako ve scéně, jen bez nastavení kalendáře (pracovní doba ani délka zaměření).
    $company = Companies::create('Bez kalendáře');
    $worker = Companies::user();
    Companies::addMember($company, $worker);
    $customer = Rooms::sms($company, '604555666')->senderPersonId ?? throw new LogicException('Zpráva nepřiřadila zákazníka.');
    $this->scene = new Appointments($company, $worker->id, $customer, Jobs::create($company, $customer));
    Turns::drainEvents();
    BlindFake::knows($this->scene->jobId, 'zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');

    [$result, $error] = agreedToolTurn($this, 'S Horákovou domluveno na pondělí.', agreedToolCall($this, 'domluveno na pondělí', 'work', [['2026-11-23', null, null]]));

    expect([$result, $error])->toBe([AgreedParts::NO_CALENDAR, true])
        ->and(agreedToolAppointments($this))->toBe([]);
});

it('termín jiné zakázky jako appointment_id se nezapíše: „takový termín u téhle zakázky nenajdu“', function () {
    $other = $this->scene->otherCustomer();
    $foreign = $other->held($this->scene->tradesman(), Appointments::slot('2026-11-12 10:00'));
    BlindFake::knows($foreign, 'termín jiné zakázky z přípravy testu; test ověřuje, že ho k téhle zakázce nezapíše');

    [$result, $error] = agreedToolTurn($this, 'Novák mi to potvrdil po telefonu.', agreedToolCall($this, 'potvrdil po telefonu', null, [], ['appointment_id' => $foreign]));

    expect([$result, $error])->toBe([RecordAgreedAppointmentTool::NO_APPOINTMENT, true])
        ->and($other->load($foreign)->state)->toBe(AppointmentState::AwaitingCustomer);
});

it('skutečná zakázka jiné firmy je „nenalezeno“ a nic se nezapíše', function () {
    $foreign = Appointments::scene(phone: '603999888');
    BlindFake::knows($foreign->jobId, 'zakázka jiné firmy z přípravy testu; test ověřuje, že ji tah nevidí');
    $call = Reply::withToolCall(RecordAgreedAppointmentTool::NAME, ['said' => 'domluveno', 'job_id' => $foreign->jobId, 'kind' => 'survey', 'parts' => [['date' => '2026-11-11', 'from_time' => '09:00', 'to_time' => null]]], id: 'call_agreed');

    [$result, $error] = agreedToolTurn($this, 'S Novákem domluveno, středa v devět.', $call);

    expect([$result, $error])->toBe([RecordAgreedAppointmentTool::NOT_RECORDED.ucfirst(JobPerson::NOT_FOUND), true])
        ->and(CompanyContext::run($foreign->company->id, fn () => Appointment::query()->count()))->toBe(0);
});

it('zaměření bez konce má délku z nastavení firmy', function () {
    [, $error] = agreedToolTurn($this, 'S Novákem mám domluveno zaměření ve středu v devět.', agreedToolCall($this, 'mám domluveno', 'survey', [['2026-11-11', '09:00', null]]));

    expect($error)->toBeFalse()
        ->and(agreedToolAppointments($this))->toBe([[AppointmentState::Agreed, [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]]]);
});

it('zákazník kývl na nabídnutý termín mimo aplikaci: čekající termín je domluvený', function () {
    $offered = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-12 10:00'));
    BlindFake::knows($offered, 'termín z přípravy testu; výpis, ze kterého by ho Bára měla, test vynechává');

    [, $error] = agreedToolTurn($this, 'Novák mi to potvrdil po telefonu.', agreedToolCall($this, 'potvrdil po telefonu', null, [], ['appointment_id' => $offered]));

    expect($error)->toBeFalse()
        ->and($this->scene->load($offered)->state)->toBe(AppointmentState::Agreed);
});

it('popis nástroje říká, na co se zeptat, když věta neříká, jestli je to domluvené, a když chybí druh nebo konec práce', function () {
    $description = app(RecordAgreedAppointmentTool::class)->definition()->description;

    expect($description)->toContain('„Máš to s ním domluvené, nebo se ho mám zeptat?“')
        ->toContain('„Zaměření, nebo práce?“')
        ->toContain('„Do kdy to mám blokovat?“');
});

it('bez jeho slov z tahu se nic nezapíše: výslovný pokyn hlídá kód', function () {
    [$result, $error] = agreedToolTurn($this, 'Dej Novákovi středu v devět.', agreedToolCall($this, 'domluveno', 'survey', [['2026-11-11', '09:00', null]]));

    expect([$result, $error])->toBe([HisWordsInTurn::NOT_HIS_WORDS, true])
        ->and(agreedToolAppointments($this))->toBe([]);
});

it('práce bez konce se nezapíše a Bára se zeptá „Do kdy to mám blokovat?“', function () {
    [$result, $error] = agreedToolTurn($this, 'S Horákovou domluveno, začínám ve středu v osm.', agreedToolCall($this, 'domluveno', 'work', [['2026-11-11', '08:00', null]]));

    expect([$result, $error])->toBe([sprintf(AgreedParts::NO_END, '2026-11-11'), true])
        ->and(agreedToolAppointments($this))->toBe([]);
});

it('den bez pracovní doby (sobota) bez času se nezapíše a Bára se zeptá na čas', function () {
    [$result, $error] = agreedToolTurn($this, 'S Horákovou domluveno na sobotu.', agreedToolCall($this, 'domluveno na sobotu', 'work', [['2026-11-14', null, null]]));

    expect([$result, $error])->toBe([sprintf(AgreedParts::NO_WORKING_DAY, '2026-11-14'), true])
        ->and(agreedToolAppointments($this))->toBe([]);
});

it('čas obsazený domluveným termínem: nic se nezapíše, Bára dostane pokyn nabídnout volno', function () {
    $other = $this->scene->otherCustomer();
    $other->agreed(Appointments::slot('2026-11-11 09:00'));
    Turns::drainEvents();

    [$result, $error] = agreedToolTurn($this, 'S Novákem mám domluveno zaměření ve středu v devět.', agreedToolCall($this, 'mám domluveno', 'survey', [['2026-11-11', '09:00', null]]));

    expect([$result, $error])->toBe([RecordAgreedAppointmentTool::TIME_TAKEN, true])
        ->and(agreedToolAppointments($this))->toBe([]);
});

it('čas drží čekající žádost jiného zákazníka: nic se nezapíše, Bára řekne čí a zeptá se, druhý zákazník nic nedostane', function () {
    $other = $this->scene->otherCustomer();
    $held = $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));
    Turns::drainEvents();
    $outbound = TradesmanTurns::outbound($this->scene->company);

    [$result, $error] = agreedToolTurn($this, 'S Novákem mám domluveno zaměření ve středu v devět.', agreedToolCall($this, 'mám domluveno', 'survey', [['2026-11-11', '09:00', null]]));

    expect($error)->toBeTrue()
        ->and($result)->toStartWith(explode('%s', RecordAgreedAppointmentTool::COLLIDES)[0])
        ->toContain($held)->toContain($other->jobId)
        ->and(agreedToolAppointments($this))->toBe([])
        ->and($other->load($held)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe($outbound);
});

it('zakázku, která ve firmě není, nezaloží: pravdivé „nenalezeno“', function () {
    BlindFake::knows($missing = '0196f000-0000-7000-8000-000000000001', 'vymyšlené id schválně: test ověřuje, že neznámá zakázka nic nezapíše');
    $call = Reply::withToolCall(RecordAgreedAppointmentTool::NAME, ['said' => 'domluveno', 'job_id' => $missing, 'kind' => AppointmentKind::Survey->value, 'parts' => [['date' => '2026-11-11', 'from_time' => '09:00', 'to_time' => null]]], id: 'call_agreed');

    [$result, $error] = agreedToolTurn($this, 'S Novákem domluveno, středa v devět.', $call);

    expect([$result, $error])->toBe([RecordAgreedAppointmentTool::NOT_RECORDED.ucfirst(JobPerson::NOT_FOUND), true])
        ->and(agreedToolAppointments($this))->toBe([]);
});

it('stejný zápis dvakrát v jedné zprávě je jeden termín', function () {
    $call = agreedToolCall($this, 'mám domluveno', 'survey', [['2026-11-11', '09:00', null]]);
    $again = agreedToolCall($this, 'mám domluveno', 'survey', [['2026-11-11', '09:00', null]], id: 'call_again');
    $model = TradesmanTurns::ask($this->scene, 'S Novákem mám domluveno zaměření ve středu v devět.', [$call, $again, Reply::withText('Hotovo.')]);
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[1][0])->toStartWith(explode('%s', RecordAgreedAppointmentTool::ALREADY_RECORDED)[0])
        ->and(agreedToolAppointments($this))->toHaveCount(1);
});

it('nový čas i nabídnutý termín zároveň se nezapíše', function () {
    $offered = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-12 10:00'));
    BlindFake::knows($offered, 'termín z přípravy testu; výpis, ze kterého by ho Bára měla, test vynechává');

    [$result, $error] = agreedToolTurn($this, 'Novák to potvrdil, domluveno.', agreedToolCall($this, 'domluveno', 'survey', [['2026-11-11', '09:00', null]], ['appointment_id' => $offered]));

    expect([$result, $error])->toBe([RecordAgreedAppointmentTool::TIME_OR_OFFERED, true])
        ->and($this->scene->load($offered)->state)->toBe(AppointmentState::AwaitingCustomer);
});
