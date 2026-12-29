<?php

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Returned\ReturnedChanges;
use App\Domain\Rooms\Outbound\Returned\ReturnedMatters;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rules;

/*
 * Potvrzení čtvrtka zákazníkovi čeká na odeslání, řemeslník navrhne přesun na pátek (potvrzení se stáhne) a pátek padne,
 * takže platí zase čtvrtek (#2449). Zakladatel 25. 12. 2026: „Potvrdit čtvrtek rovnou (Doporučeno)“. „Teď“ je pondělí
 * 9. 11. 2026 10:00, zákazník nemá jméno.
 *
 * | Pátek padne | Zákazník | Řemeslník |
 * |---|---|---|
 * | dohoda o termínech povoluje | dostane potvrzení čtvrtka, jednou | dozví se to |
 * | „zeptej se“ | potvrzení až po „ano“ | otázka; po „ne“ už další nedostane |
 * | „zeptej se“, otázka čeká, mezitím další návrh a „ano“ | nic | dozví se proč; po dalším pádu nová otázka |
 * | potvrzení ještě čeká ve frontě, nebo čtvrtek už ví jinak, nebo přesun založil sám | nic navíc | nic |
 * | „mluvím jen já“, nebo čtvrtek už začal | nic | dozví se, že zákazník o termínu neví |
 * | mezitím čeká další přesun, čtvrtek je zrušený, nebo řemeslník potvrzení vrátil | nic | nic |
 */
uses(CleanDatabase::class);

const RETURNED_CONFIRMED = 'Termín ve čtvrtek 12. listopadu v 11:00 platí dál, zákazníkovi ho potvrdím.';

const RETURNED_QUESTION = 'Termín ve čtvrtek 12. listopadu v 11:00 platí dál, ale zákazník to ode mě ještě neví. Mám mu ho potvrdit?';

const RETURNED_UNKNOWN = 'Zákazník ještě neví, že termín ve čtvrtek 12. listopadu v 11:00 platí';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    InvoiceMessages::realOutbound();
    Outbound::at('2026-11-09 10:00');
    GrantedAreas::install(true);
    app(EventConsumers::class)->run();
    $this->scene = Appointments::scene();
    $this->thursday = $this->scene->held($this->scene->assistant(), Appointments::slot('2026-11-12 11:00'));
    Appointments::ok($this->scene->confirm($this->scene->tradesman(), $this->thursday));
    // Čas události píše databáze skutečným `now()`, zprávy zastavenými hodinami: domluva dostane čas scény.
    DB::connection(Connections::OWNER)->update("update domain_events set occurred_at = '2026-11-09 10:00+01' where type = 'appointment.agreed' and aggregate_id = ?", [$this->thursday]);
    returnedConsumers();
});

afterEach(fn () => Outbound::resetClock());

/** Konzumenti doběhnou do konce: pravidlo vrácené změny čte uvolnění přesunu až v dalším průchodu. */
function returnedConsumers(): void
{
    while (app(EventConsumers::class)->run() > 0);
}

/** Řemeslník navrhne místo čtvrtka pátek 9:00 a fronta potvrzení čtvrtka stáhne; vrátí ID přesunu. */
function returnedMoveProposed(mixed $test, string $to = '2026-11-13 09:00', string $at = '2026-11-09 10:02'): string
{
    $moved = Appointments::id(Appointments::ok($test->scene->propose($test->scene->tradesman(), $test->thursday, Appointments::slot($to))));
    Outbound::dispatch($at);
    returnedConsumers();
    $confirmations = returnedConfirmations($test);
    expect(end($confirmations))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('appointment_not_agreed');

    return $moved;
}

/** Zákazník přesun `$moved` odmítne a konzumenti doběhnou. */
function returnedMoveDeclined(mixed $test, string $moved): void
{
    Appointments::ok($test->scene->decline($test->scene->customer(), $moved));
    returnedConsumers();
}

/** @return list<RoomMessage> potvrzení termínu od nejstaršího */
function returnedConfirmations(mixed $test): array
{
    return array_values(array_filter(Outbound::outgoing($test->scene->company, HoldTurns::room($test->scene)), fn (RoomMessage $message): bool => $message->template === AppointmentConfirmedTemplate::NAME));
}

/** @return list<string> potvrzení termínu, která zákazníkovi odešla */
function returnedSms(): array
{
    return array_values(array_filter(array_column(Outbound::sms(), 'text'), fn (string $text): bool => str_contains($text, 'platí to: ve čtvrtek 12. listopadu v 11:00')));
}

/** @return list<Proposal> karty a oznámení druhu `$type`, jejichž text obsahuje „čtvrtek 12. listopadu“ */
function returnedCards(mixed $test, string $type): array
{
    return array_values(array_filter(Outbound::proposals($test->scene->company), fn (Proposal $card): bool => $card->type === $type && str_contains((string) ($card->payload['text'] ?? ''), 'čtvrtek 12. listopadu')));
}

/** @return list<string> */
function returnedTexts(mixed $test, string $type): array
{
    return array_map(fn (Proposal $card): string => $card->payload['text'], returnedCards($test, $type));
}

it('pátek padne: čtvrtek se zákazníkovi potvrdí rovnou, jednou, a řemeslník se to dozví', function (Closure $falls) {
    $moved = returnedMoveProposed($this);

    $falls($this->scene, $moved);
    returnedConsumers();

    expect($this->scene->load($moved)->state)->toBe(AppointmentState::Released)
        ->and(returnedConfirmations($this))->toHaveCount(2)
        ->and(returnedConfirmations($this)[1])->status->toBe(OutboundStatus::Queued)->initiated_by->toBe(InitiatedBy::Assistant)
        ->and(returnedTexts($this, 'notice'))->toBe([RETURNED_CONFIRMED])
        ->and(returnedCards($this, 'approval'))->toBe([]);

    Outbound::dispatch('2026-11-10 13:00');
    returnedConsumers();
    expect(returnedSms())->toHaveCount(1);
})->with([
    'zákazník ho odmítne' => [fn (Appointments $scene, string $moved) => Appointments::ok($scene->decline($scene->customer(), $moved))],
    'řemeslník ho uvolní' => [fn (Appointments $scene, string $moved) => Appointments::ok($scene->release($scene->tradesman(), $moved))],
    'zákazník ho do lhůty nepotvrdí a Bára ho uvolní' => [function (Appointments $scene, string $moved): void {
        Outbound::at('2026-11-10 12:01');
        foreach (range(1, 3) as $ignored) {
            Appointments::timers();
            returnedConsumers();
        }
    }],
]);

it('opakované zpracování téže události druhé potvrzení ani oznámení nezaloží', function () {
    $moved = returnedMoveProposed($this);
    returnedMoveDeclined($this, $moved);

    $replay = fn () => CompanyContext::run($this->scene->company->id, function () use ($moved): void {
        $event = DB::table('domain_events')->where('type', 'appointment.released')->where('aggregate_id', $moved)->sole();
        app(ReturnedChanges::class)->handle(StoredEvent::fromRow($event, app(EventTypes::class)));
    });
    $replay();
    Outbound::dispatch('2026-11-09 10:05');
    $replay();

    expect(returnedConfirmations($this))->toHaveCount(2)
        ->and(returnedTexts($this, 'notice'))->toBe([RETURNED_CONFIRMED])
        ->and(returnedSms())->toHaveCount(1);
});

it('dohoda „zeptej se“: Bára se zeptá a potvrzení odejde až po „ano“', function () {
    GrantedAreas::install(false);
    $moved = returnedMoveProposed($this);

    returnedMoveDeclined($this, $moved);
    Outbound::dispatch('2026-11-09 10:05');

    expect(returnedTexts($this, 'approval'))->toBe([RETURNED_QUESTION])
        ->and(returnedConfirmations($this))->toHaveCount(1)
        ->and(returnedTexts($this, 'notice'))->toBe([])
        ->and(returnedSms())->toBe([]);

    Appointments::ok(Proposals::answer($this->scene->company, $this->scene->workerId, returnedCards($this, 'approval')[0]->id, ['decision' => 'approve']));
    returnedConsumers();
    Outbound::dispatch('2026-11-09 10:10');

    expect(returnedConfirmations($this))->toHaveCount(1)
        ->and(returnedSms())->toHaveCount(1);
});

/** Řemeslník odpoví na poslední otázku o čtvrtku a konzumenti doběhnou; vrátí její kartu po vyřízení. */
function returnedAnswer(mixed $test, string $decision): Proposal
{
    $questions = returnedCards($test, 'approval');
    $id = end($questions)->id;
    Appointments::ok(Proposals::answer($test->scene->company, $test->scene->workerId, $id, ['decision' => $decision]));
    returnedConsumers();

    return Proposals::load($test->scene->company, $id);
}

it('dohoda „zeptej se“ a řemeslník řekl ne: další padlý přesun druhou otázku nezaloží', function () {
    GrantedAreas::install(false);
    returnedMoveDeclined($this, returnedMoveProposed($this));
    returnedAnswer($this, 'decline');

    returnedMoveDeclined($this, returnedMoveProposed($this, '2026-11-13 13:00'));
    Outbound::dispatch('2026-11-09 10:10');

    expect(returnedTexts($this, 'approval'))->toBe([RETURNED_QUESTION])
        ->and(returnedSms())->toBe([]);
});

it('otázka čeká a řemeslník navrhne další čas: po „ano“ čtvrtek neodejde, karta řekne proč, a po dalším pádu se Bára zeptá znovu', function () {
    GrantedAreas::install(false);
    returnedMoveDeclined($this, returnedMoveProposed($this));
    $again = Appointments::id(Appointments::ok($this->scene->propose($this->scene->tradesman(), $this->thursday, Appointments::slot('2026-11-13 13:00'))));

    $card = returnedAnswer($this, 'approve');
    Outbound::dispatch('2026-11-09 10:10');

    expect($card->outcome)->toBe(SettlementOutcome::Failed)
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(ProposalTypes::class)->get('approval')->spokenAnswer($card)))
        ->toBe('Schváleno, ale nešlo to: Neodešla, protože to, co říká, mezitím přestalo platit.')
        ->and(returnedConfirmations($this))->toHaveCount(1)
        ->and(returnedConfirmations($this)[0])->status->toBe(OutboundStatus::Withdrawn)->attempt->toBe(1)
        ->and(returnedSms())->toBe([]);

    returnedMoveDeclined($this, $again);
    expect(array_map(fn (Proposal $question): ?SettlementOutcome => $question->outcome, returnedCards($this, 'approval')))->toBe([SettlementOutcome::Failed, null]);

    returnedAnswer($this, 'approve');
    Outbound::dispatch('2026-11-09 10:20');
    expect(returnedSms())->toHaveCount(1);
});

it('firmy se nevidí: uvolnění přesunu zpracované v kontextu cizí firmy nic nezaloží', function () {
    $other = Companies::create('Dvořák');
    $moved = returnedMoveProposed($this);
    Appointments::ok($this->scene->decline($this->scene->customer(), $moved));
    $event = CompanyContext::run($this->scene->company->id, fn () => app(EventLog::class)->latest(AppointmentReleased::class, $moved));

    CompanyContext::run($other->id, fn () => app(ReturnedChanges::class)->handle($event));

    expect(Outbound::proposals($other))->toBe([])
        ->and(returnedConfirmations($this))->toHaveCount(1);
});

it('pátek padne dřív, než se potvrzení čtvrtka stáhne: odejde to původní a nic navíc', function () {
    $moved = Appointments::id(Appointments::ok($this->scene->propose($this->scene->tradesman(), $this->thursday, Appointments::slot('2026-11-13 09:00'))));

    returnedMoveDeclined($this, $moved);
    Outbound::dispatch('2026-11-09 10:02');

    expect(returnedConfirmations($this))->toHaveCount(1)
        ->and(returnedSms())->toHaveCount(1)
        ->and(returnedTexts($this, 'notice'))->toBe([]);
});

it('zákazník, který o čtvrtku od domluvy ví z jiné zprávy, potvrzení znovu nedostane', function () {
    $moved = returnedMoveProposed($this);
    CompanyContext::run($this->scene->company->id, function (): void {
        $reminder = app(MessageTemplates::class)->render(TomorrowConfirmTemplate::NAME, AppointmentTime::in(Company::current()->timezone, Appointments::at('2026-11-12 11:00')));
        Appointments::ok(app(CustomerOutbox::class)->send(Actor::assistant($this->scene->company->id), HoldTurns::room($this->scene), $reminder, InitiatedBy::Assistant, null, AppointmentMessageKey::of('test:reminder', $this->thursday)));
    });

    returnedMoveDeclined($this, $moved);

    expect(returnedConfirmations($this))->toHaveCount(1)
        ->and(returnedTexts($this, 'notice'))->toBe([])
        ->and(returnedCards($this, 'approval'))->toBe([]);
});

it('o přesun žádal zákazník a řemeslník ho odmítl: potvrzení se znovu neposílá, zákazník čtvrtek zná', function () {
    $moved = Appointments::id(Appointments::ok($this->scene->propose($this->scene->customer(), $this->thursday, Appointments::slot('2026-11-13 09:00'))));
    Outbound::dispatch('2026-11-09 10:02');
    expect(returnedConfirmations($this)[0]->status)->toBe(OutboundStatus::Withdrawn);

    Appointments::ok($this->scene->decline($this->scene->tradesman(), $moved));
    returnedConsumers();

    expect(returnedConfirmations($this))->toHaveCount(1)
        ->and(returnedTexts($this, 'notice'))->not->toContain(RETURNED_CONFIRMED);
});

// Review #2458 S1: poslední žádost podala strana zákazníka, přesun ale založil řemeslník a kvůli němu se potvrzení stáhlo.
it('zákazník na navržený pátek odpoví jiným časem a řemeslník ho odmítne: čtvrtek se zákazníkovi potvrdí', function () {
    $moved = returnedMoveProposed($this);
    Appointments::ok($this->scene->propose($this->scene->customer(), $moved, Appointments::slot('2026-11-13 13:00')));
    returnedConsumers();

    Appointments::ok($this->scene->decline($this->scene->tradesman(), $moved));
    returnedConsumers();
    Outbound::dispatch('2026-11-09 10:10');

    expect(returnedConfirmations($this))->toHaveCount(2)
        ->and(returnedTexts($this, 'notice'))->toBe([RETURNED_CONFIRMED])
        ->and(returnedSms())->toHaveCount(1);
});

// Review #2458 S2.
it('otázka čeká a dohoda mezitím potvrzení povolí: další padlý přesun nic nepošle, čtvrtek odejde jednou až po „ano“', function () {
    GrantedAreas::install(false);
    returnedMoveDeclined($this, returnedMoveProposed($this));
    GrantedAreas::install(true);

    returnedMoveDeclined($this, returnedMoveProposed($this, '2026-11-13 13:00'));
    Outbound::dispatch('2026-11-09 10:10');
    expect(returnedConfirmations($this))->toHaveCount(1)
        ->and(returnedTexts($this, 'approval'))->toBe([RETURNED_QUESTION])
        ->and(returnedSms())->toBe([]);

    returnedAnswer($this, 'approve');
    Outbound::dispatch('2026-11-09 10:20');
    expect(returnedConfirmations($this))->toHaveCount(1)
        ->and(returnedSms())->toHaveCount(1);
});

it('dva přesuny padnou po sobě: potvrzení, které stáhl druhý, odejde znovu a řemeslník se to dozví i podruhé', function () {
    returnedMoveDeclined($this, returnedMoveProposed($this));

    returnedMoveDeclined($this, returnedMoveProposed($this, '2026-11-13 13:00', '2026-11-09 10:10'));
    Outbound::dispatch('2026-11-09 10:20');

    expect(returnedConfirmations($this))->toHaveCount(3)
        ->and(returnedTexts($this, 'notice'))->toBe([RETURNED_CONFIRMED, RETURNED_CONFIRMED])
        ->and(returnedSms())->toHaveCount(1);
});

it('novější potvrzení jiného termínu firmy nevadí: čtvrtek se potvrdí', function () {
    $moved = returnedMoveProposed($this);
    Outbound::at('2026-11-09 10:05');
    $other = $this->scene->otherCustomer();
    $wednesday = $other->held($other->assistant(), Appointments::slot('2026-11-11 11:00'));
    Appointments::ok($other->confirm($other->tradesman(), $wednesday));
    returnedConsumers();
    expect(array_filter(Outbound::outgoing($other->company, HoldTurns::room($other)), fn (RoomMessage $message): bool => $message->template === AppointmentConfirmedTemplate::NAME))->toHaveCount(1);

    returnedMoveDeclined($this, $moved);

    expect(returnedConfirmations($this))->toHaveCount(2)
        ->and(returnedTexts($this, 'notice'))->toBe([RETURNED_CONFIRMED]);
});

it('přesun padne ve 22:30: potvrzení počká na ráno a odejde v 8:00', function () {
    $moved = returnedMoveProposed($this);
    Outbound::at('2026-11-09 22:30');

    returnedMoveDeclined($this, $moved);
    Outbound::dispatch('2026-11-09 22:40');
    expect(returnedConfirmations($this)[1]->status)->toBe(OutboundStatus::Queued)
        ->and(returnedSms())->toBe([]);

    Outbound::dispatch('2026-11-10 08:00');
    expect(returnedSms())->toHaveCount(1);
});

it('potvrzení puštěné dohodou čeká na ráno a řemeslník mezitím řekne „u termínů se ptej“: neodejde a řemeslník to ví', function () {
    $moved = returnedMoveProposed($this);
    Outbound::at('2026-11-09 21:00');
    returnedMoveDeclined($this, $moved);
    Outbound::at('2026-11-09 21:30');
    Appointments::ok(Rules::agree($this->scene->company, 'autonomy', 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'appointments']));

    Outbound::dispatch('2026-11-10 08:00');
    returnedConsumers();

    expect(returnedConfirmations($this)[1])->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('agreement_asks')
        ->and(returnedSms())->toBe([])
        ->and(array_filter(returnedTexts($this, 'notice'), fn (string $text): bool => str_starts_with($text, RETURNED_UNKNOWN)))->toHaveCount(1);
});

it('zákaz řemeslníka: zákazníkovi nic, řemeslník se místo otázky dozví, že zákazník o termínu neví', function (Closure $forbid, bool $granted) {
    GrantedAreas::install($granted);
    $moved = returnedMoveProposed($this);
    $forbid($this->scene);

    returnedMoveDeclined($this, $moved);

    expect(returnedConfirmations($this))->toHaveCount(1)
        ->and(returnedCards($this, 'approval'))->toBe([])
        ->and(returnedTexts($this, 'notice'))->toHaveCount(1)
        ->and(returnedTexts($this, 'notice')[0])->toStartWith(RETURNED_UNKNOWN);
})->with([
    '„mluvím jen já“' => [fn (Appointments $scene) => Outbound::silent($scene->company, $scene->customerId)],
    'dohoda „nikdy nezahajuj“' => [fn (Appointments $scene) => Appointments::ok(Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true, 'topic' => 'appointments']))],
    'dohoda „nikdy nezahajuj“ na zakázce termínu (#137)' => [fn (Appointments $scene) => Appointments::ok(Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => true]))],
])->with(['dohoda o termínech povoluje' => true, '„zeptej se“' => false]);

it('zákaz na člověku a povolení na zakázce termínu: čtvrtek se zákazníkovi potvrdí a zpráva zakázku nese (#137)', function () {
    $moved = returnedMoveProposed($this);
    Appointments::ok(Rules::agree($this->scene->company, 'never_initiate', 'person', $this->scene->customerId, Rules::COMPOSED, ['forbids' => true]));
    Appointments::ok(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->scene->jobId, Rules::COMPOSED, ['forbids' => false]));

    returnedMoveDeclined($this, $moved);

    expect(array_map(fn (RoomMessage $message) => $message->job_id, returnedConfirmations($this)))->toBe([$this->scene->jobId, $this->scene->jobId])
        ->and(returnedTexts($this, 'notice'))->toBe([RETURNED_CONFIRMED]);
});

it('zákazník psal a řemeslník mu mezitím odpověděl sám: čtvrtek se potvrdí stejně, potvrzení není odpověď na dotaz', function () {
    $moved = returnedMoveProposed($this);
    expect(returnedConfirmations($this)[0]->reply_to_id)->not->toBeNull();
    expect(app(TradesmanMessages::class)->write($this->scene->tradesman(), HoldTurns::room($this->scene), 'Ozvu se zítra.', null, 'test:own')->ok())->toBeTrue();

    returnedMoveDeclined($this, $moved);

    expect(returnedConfirmations($this))->toHaveCount(2)
        ->and(returnedTexts($this, 'notice'))->toBe([RETURNED_CONFIRMED]);
});

it('zprávy zákazníkům jsou vypnuté: řemeslník místo „potvrdím“ slyší, že zákazník o termínu neví', function () {
    $moved = returnedMoveProposed($this);
    expect(Outbound::window($this->scene->company, [])->ok())->toBeTrue();

    returnedMoveDeclined($this, $moved);

    expect(returnedTexts($this, 'notice'))->toHaveCount(1)
        ->and(returnedTexts($this, 'notice')[0])->toStartWith(RETURNED_UNKNOWN);
});

// Pravidlo se ptá modulu u každé události každé firmy (review #2447 kolo 2, L3).
it('událost, která přesun neuvolnila, se odbaví podle typu bez čtení databáze', function () {
    $moved = returnedMoveProposed($this);

    CompanyContext::run($this->scene->company->id, function () use ($moved): void {
        $event = app(EventLog::class)->latest(AppointmentRequested::class, $moved);
        $matter = app(ReturnedMatters::class)->get(Appointment::AGGREGATE);
        DB::enableQueryLog();
        $returned = $matter->returnedBy($event);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        expect($returned)->toBeNull()->and($queries)->toBe([]);
    });
});

it('přesun padne, až když čtvrtek začal: zákazníkovi nic, řemeslník se to dozví', function () {
    GrantedAreas::install(false);
    $moved = returnedMoveProposed($this);

    Outbound::at('2026-11-12 11:01');
    foreach (range(1, 3) as $ignored) {
        Appointments::timers();
        returnedConsumers();
    }

    expect($this->scene->load($moved)->state)->toBe(AppointmentState::Released)
        ->and(returnedConfirmations($this))->toHaveCount(1)
        ->and(returnedCards($this, 'approval'))->toBe([])
        ->and(returnedTexts($this, 'notice'))->toContain(RETURNED_UNKNOWN.'. Včas se mi to říct nepodařilo. Napiš nebo zavolej, ať to ví.');
});

it('čtvrtek po padlém pátku neplatí: potvrzení neodejde', function (Closure $meanwhile) {
    $moved = returnedMoveProposed($this);
    Appointments::ok($this->scene->decline($this->scene->customer(), $moved));
    $meanwhile($this->scene, $this->thursday);

    returnedConsumers();

    expect(returnedConfirmations($this))->toHaveCount(1)
        ->and(returnedTexts($this, 'notice'))->not->toContain(RETURNED_CONFIRMED);
})->with([
    'řemeslník navrhl další čas' => [fn (Appointments $scene, string $thursday) => Appointments::ok($scene->propose($scene->tradesman(), $thursday, Appointments::slot('2026-11-13 13:00')))],
    'řemeslník čtvrtek zrušil' => [fn (Appointments $scene, string $thursday) => Appointments::ok($scene->cancel($scene->tradesman(), $thursday))],
]);

it('potvrzení, které řemeslník sám vrátil, další padlý přesun znovu nepošle', function () {
    returnedMoveDeclined($this, returnedMoveProposed($this));
    Appointments::ok(Outbound::undo($this->scene->company, returnedConfirmations($this)[1]->id));

    $again = Appointments::id(Appointments::ok($this->scene->propose($this->scene->tradesman(), $this->thursday, Appointments::slot('2026-11-13 13:00'))));
    returnedMoveDeclined($this, $again);

    expect(returnedConfirmations($this))->toHaveCount(2)
        ->and(returnedConfirmations($this)[1]->status)->toBe(OutboundStatus::Undone);
});
