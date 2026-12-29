<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\AcceptOfferedTime;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedDiscount\RelayedDiscountClaim;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\InvoiceFacts\InvoiceFactsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rules\Defaults\DefaultAgreements;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Arch\ActionTypes;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Výchozí dohody nové firmy (#1791, `DefaultAgreements`) s produkční vazbou povolení (`AutonomyRules`, žádné
 * `GrantedAreas`), přes šev tahu zákazníka s fake modelem. Firma scény dostane výchozí dohody stejnou akcí jako při
 * registraci; bez nich (ostatní testy) se Bára zeptá. Zakladatel 5. 12. 2026: „DELAME AUTONOM,NIOHO ASISTENTA HALO, NE VSUDE BUDE
 * POTVRZENI“; termín z volných časů „Sama všude (Doporučeno)“: výloha, SMS i e-mail, Bára termín potvrdí hned,
 * řemeslník dostane oznámení a může ho zrušit. Okraje „zákazník bez kontaktu“ a „mluvím jen já“ rozhodl orchestrátor.
 *
 * | situace | výsledek |
 * |---|---|
 * | zákazník vybere volný čas (výloha, SMS, e-mail) | termín domluvený, řemeslník oznámení, žádná „Žádost o termín“ |
 * | čas se kryje s jiným čekajícím termínem | čeká, oznámení o srážce |
 * | čas domluveného termínu, dnešek, mimo volno, zítřek po 16:00 | odmítnuto s volnými časy |
 * | zákazník bez kontaktu | termín domluvený, oznámení řekne, že kontakt chybí |
 * | zákazník „mluvím jen já“ | termín čeká na řemeslníka, karta |
 * | firma bez výchozích dohod | termín čeká na řemeslníka, karta |
 * | cena, sleva | karta, jako dnes |
 * | šablona o termínu z myšlení | odejde a řemeslník dostane oznámení (#56, podrobně `AppointmentTemplatesAgreementTest`) |
 * | částka a splatnost vystavené faktury (tvrzení `invoice`, vlastní oblast `invoice_facts`, #1930) | odejde a řemeslník dostane oznámení |
 * | šablona o penězích nebo o faktuře z myšlení | karta, jako dnes: modul oblasti značku nenese |
 * | šablona zpráv z myšlení (upomínka) i s výchozí dohodou o zprávách | karta: dohoda pouští jen zprávy vlastními slovy (#2023) |
 * | faktura (asistent) | odmítnuto, jako dnes |
 * | ruční platba (parťák za uživatele) | karta, jako dnes: platba je bez oblasti (#1613) |
 * | každý typ akce | povolení dostane jen typ z oblasti termínů (#1613) |
 * | každá šablona zprávy | oblast, téma i verdikt brány podle tabulky; termíny a připomenutí nabídky podle výchozí dohody (#56) |
 */

uses(CleanDatabase::class);

const DEFAULT_AUTONOMY_NOTICE = 'Domluvila jsem termín středa 11. 11. v 9:00. Když se ti nehodí, napiš mi a zruším ho.';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => HoldTurns::repair());

/** Firma `$company` dostane výchozí dohody nové firmy od řemeslníka `$tradesman`, jako při registraci. */
function defaultAgreementsAgreed(Company $company, Actor $tradesman): void
{
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        Rules::id(CompanyActions::run($company, $agreement, actor: $tradesman));
    }
}

/** Scéna, jejíž firma má výchozí dohody. */
function defaultAutonomyBase(): Appointments
{
    $scene = Appointments::scene();
    defaultAgreementsAgreed($scene->company, $scene->tradesman());

    return $scene;
}

/** Scéna se zákazníkem `$person` (místnost už má) a jeho vlastní zakázkou, ve firmě a u řemeslníka scény `$base`. */
function defaultAutonomyScene(Appointments $base, string $person): Appointments
{
    return new Appointments($base->company, $base->workerId, $person, Jobs::create($base->company, $person));
}

/** Zákazník, který napsal kanálem `$channel` (výloha, e-mail; SMS má scéna sama). */
function defaultAutonomyChannel(string $channel): Appointments
{
    $base = defaultAutonomyBase();

    return $channel === 'sms' ? $base : defaultAutonomyScene($base, Outbound::customer($base->company, $channel)['person']);
}

it('zákazník vybere volný čas v kterémkoli kanálu: termín je rovnou domluvený a řemeslník dostane oznámení', function (string $channel) {
    $scene = defaultAutonomyChannel($channel);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    expect(Turns::steps($scene->company))->toContain('gate_decision:execute_and_notify')
        ->and(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(HoldTurns::otherProposals($scene))->toBe([['notice', DEFAULT_AUTONOMY_NOTICE]])
        ->and(HoldTurns::questions($scene))->not->toContain('appointment_request')
        ->and($result->text)->toStartWith('Termín je domluvený a řemeslník dostal zprávu.');
})->with(['výloha' => 'storefront', 'SMS' => 'sms', 'e-mail' => 'email']);

it('čas, který se kryje s jiným čekajícím termínem, čeká a řemeslník se dozví o srážce', function () {
    $scene = defaultAutonomyBase();
    $other = $scene->otherCustomer();
    $other->held($other->assistant(), Appointments::slot('2026-11-11 09:00'));

    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));
    $mine = array_values(array_filter(HoldTurns::appointments($scene), fn ($appointment) => $appointment->job_id === $scene->jobId));

    expect($mine[0]->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(HoldTurns::otherProposals($scene)[0][1])->toContain('Kryje se s jiným čekajícím termínem');
});

it('čas domluveného termínu, dnešek, čas mimo volno ani zítřek po mezi se nedomluví a Bára dostane volné časy', function (Closure $setup, string $slot) {
    $scene = defaultAutonomyBase();
    $setup($scene);
    $before = count(HoldTurns::appointments($scene));

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot($slot), $scene->jobId));

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toStartWith('Termín se nepodržel:')
        ->and(HoldTurns::freeSlots($result))->not->toBe([])
        ->and(HoldTurns::appointments($scene))->toHaveCount($before)
        ->and(HoldTurns::otherProposals($scene))->toBe([]);
})->with([
    'čas domluveného termínu' => [function (Appointments $scene) {
        $other = $scene->otherCustomer();
        $other->agreed(Appointments::slot('2026-11-11 09:00'));
    }, '2026-11-11 09:00'],
    'dnešek' => [fn () => null, '2026-11-09 14:00'],
    'mimo pracovní dobu' => [fn () => null, '2026-11-11 17:00'],
    // Jedna mez lhůty i pro rovnou domluvený termín (#1793): zítřek jen do 16:00.
    'zítřejší čas po 16:00' => [fn () => test()->travelTo(Appointments::at('2026-11-10 16:30')), '2026-11-11 09:00'],
]);

it('zákazník bez kontaktu: termín je domluvený a oznámení řekne, že kontakt chybí', function () {
    $base = defaultAutonomyBase();
    $person = (string) Appointments::ok(CompanyActions::run($base->company, new CreatePerson('Jana Malá', roles: [PersonRole::Customer])))->data['person_id'];
    Rooms::receive($base->company, new IncomingMessage('storefront', 'storefront', (string) Str::uuid7(), 'Hodila by se mi středa v devět.', senderPersonId: $person));
    $scene = defaultAutonomyScene($base, $person);

    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    expect(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(HoldTurns::otherProposals($scene))->toBe([['notice', DEFAULT_AUTONOMY_NOTICE.' Kontakt na zákazníka chybí.']]);
});

it('zákazník „mluvím jen já“ i firma bez výchozích dohod: termín čeká na řemeslníka a ten dostane kartu', function (bool $defaults, bool $silent) {
    $scene = $defaults ? defaultAutonomyBase() : Appointments::scene();
    $silent && Appointments::ok(CompanyActions::run($scene->company, new SetReplyMode($scene->customerId, ReplyMode::Silent)));

    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    expect(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(HoldTurns::questions($scene))->toContain('appointment_request')
        ->and(HoldTurns::otherProposals($scene))->toBe([]);
})->with(['mluvím jen já' => [true, true], 'bez výchozích dohod' => [false, false]]);

it('odpověď s potvrzenou cenou jde dál na kartu a zákazník cenu nedostane', function () {
    PriceList::acceptSignatures();
    $company = Companies::create('Hájek podlahy');
    defaultAgreementsAgreed($company, Rules::tradesman($company));
    $id = PriceList::confirmedItem($company);
    $room = ReplyTurns::room($company);
    FakeModel::swap([ReplyTurns::call('Pokládka vyjde orientačně {claim:1}.', [['kind' => 'price', 'price_item_id' => $id, 'quantity' => 12]]), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);

    expect(Turns::steps($company))->toContain('gate_decision:propose')
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT]);
});

it('výchozí dohody dají povolení oblasti termínů i s jejími šablonami a tvrzení o faktuře: cena, sleva a ostatní šablony z myšlení jdou na kartu, fakturu asistent dál nevystaví', function (string $type, string $decision) {
    $scene = defaultAutonomyBase();

    expect(app(RiskPolicy::class)->decideFor(Actor::assistant($scene->company->id), $type, [new Target(Person::ref($scene->customerId), Relation::Subject)])->verdict->value)->toBe($decision);
})->with([
    'podržení termínu' => [HoldAppointment::class, 'execute_and_notify'],
    'cena' => [PriceClaim::class, 'propose'],
    'částka a splatnost vystavené faktury' => [InvoiceClaim::class, 'execute_and_notify'],
    'předaná sleva' => [RelayedDiscountClaim::class, 'propose'],
    'faktura' => [IssueDocument::class, 'reject'],
    'šablona termínů z myšlení' => [AppointmentsArea::class, 'execute_and_notify'],
    // Review #1933 L3: oblast faktury je povolená výchozí dohodou, šablona z myšlení přesto jde na kartu.
    'šablona o faktuře z myšlení' => [InvoiceFactsArea::class, 'propose'],
    'šablona o penězích z myšlení' => [MoneyArea::class, 'propose'],
    // #2023: výchozí dohoda o zprávách pustí jen zprávy vlastními slovy; zakladatel 14. 12. 2026 „Jen vlastní zprávy Báry (Doporučeno)“.
    'šablona zpráv z myšlení (upomínka)' => [MessagesArea::class, 'propose'],
]);

// #1613: výslovné zařazení akcí do oblastí (a „bez oblasti“); část C přidala zrušení termínu z pokynu řemeslníka, #1601 přesun,
// #1615 potvrzení nabídnutého času na „ano“ zákazníka, #231 uvolnění termínu, který zákazník do lhůty nepotvrdil.
it('s výchozími dohodami dostane povolení jen typ akce z oblasti termínů; ruční platba jde dál na kartu', function () {
    $scene = defaultAutonomyBase();
    $forUser = Actor::assistantFor($scene->company->id, $scene->workerId);
    $granted = array_values(array_filter(ActionTypes::company(), fn (string $type) => app(AreaPermissions::class)->granted($forUser, $type, [new Target(Person::ref($scene->customerId), Relation::Subject)])));

    expect($granted)->toBe([AcceptOfferedTime::class, CancelForTradesman::class, HoldAppointment::class, ProposeAppointmentTime::class, ReleaseAppointment::class])
        ->and(app(RiskPolicy::class)->decideFor($forUser, RecordManualPayment::class, [new Target(Person::ref($scene->customerId), Relation::Subject)])->verdict->value)->toBe('propose');
});

/**
 * Zařazení produkčních šablon (#1613 část B, termíny podle dohody #56): šablona => [oblast `area()`,
 * téma `topic()`, verdikt brány o oblasti s výchozími dohodami, verdikty brány o `send_customer_template` s touto
 * šablonou]. Šablona mimo katalog myšlení oblast do brány nepřidá; nástroj ji pak odmítne sám.
 *
 * @return array<string, array{?string, ?string, ?string, list<string>}>
 */
function templateAreaTable(): array
{
    return [
        'appointment_confirmed' => ['appointments', 'appointments', 'execute_and_notify', ['execute', 'execute_and_notify']],
        'still_confirming' => ['appointments', 'appointments', 'execute_and_notify', ['execute', 'execute_and_notify']],
        'confirm_reminder' => ['appointments', 'appointments', 'execute_and_notify', ['execute', 'execute_and_notify']],
        'tomorrow_confirm' => ['appointments', 'appointments', 'execute_and_notify', ['execute', 'execute_and_notify']],
        'apology_two_slots' => ['appointments', 'appointments', 'execute_and_notify', ['execute', 'execute_and_notify']],
        'apology_no_slots' => ['appointments', 'appointments', 'execute_and_notify', ['execute', 'execute_and_notify']],
        'unconfirmed_two_slots' => ['appointments', 'appointments', 'execute_and_notify', ['execute', 'execute_and_notify']],
        'receipt_confirmation' => ['message_receipts', 'message_receipts', 'execute_and_notify', ['execute', 'execute_and_notify']],
        'invoice_issued' => [null, 'money', null, ['execute']],
        'credit_note_issued' => [null, 'money', null, ['execute']],
        'invoice_reminder' => ['messages', 'money', 'propose', ['execute', 'propose']],
        'invoice_next_reminder' => ['messages', 'money', 'propose', ['execute', 'propose']],
        'quote_sent' => [null, 'money', null, ['execute']],
        'quote_accept_link' => [null, 'money', null, ['execute']],
        'quote_follow_up' => ['quote_follow_ups', 'quote_follow_ups', 'execute_and_notify', ['execute', 'execute_and_notify']],
        'accountant_pack_sent' => [null, 'accountant_pack', null, ['execute']],
        'handover_protocol_sent' => [null, 'messages', null, ['execute']],
        'handoff' => ['messages', 'messages', 'propose', ['execute']],
        'reply_pending' => ['messages', 'messages', 'propose', ['execute']],
        'principal_will_reply' => ['messages', 'messages', 'propose', ['execute']],
        'original_appointment_stands' => ['messages', 'messages', 'propose', ['execute']],
    ];
}

it('oblast, téma i verdikt brány s výchozími dohodami má každá šablona podle tabulky', function (string $template, ?string $area, ?string $topic, ?string $areaVerdict, array $gate) {
    $scene = defaultAutonomyBase();
    $module = app(MessageTemplates::class)->get($template);
    $name = fn (?string $class): ?string => $class === null ? null : app(TemplateAreas::class)->ofClass($class)?->name();
    $decide = fn (string $type): string => app(RiskPolicy::class)->decideFor(Actor::assistant($scene->company->id), $type, [new Target(Person::ref($scene->customerId), Relation::Subject)])->verdict->value;
    $tool = app(SendCustomerTemplateTool::class);
    $call = new ToolCall('call_template_area', SendCustomerTemplateTool::NAME, (string) json_encode(['template_id' => $template, 'claims' => []]));

    expect([$name($module->area()), $name($module->topic())])->toBe([$area, $topic])
        ->and($module->area() === null ? null : $decide($module->area()))->toBe($areaVerdict)
        ->and(array_map($decide, [$tool->riskType(), ...$tool->callRiskTypes($call)]))->toBe($gate);
})->with(array_combine(array_keys(templateAreaTable()), array_map(fn (string $template, array $row) => [$template, ...$row], array_keys(templateAreaTable()), templateAreaTable())));

it('tabulka zařazení šablon pokrývá každou produkční šablonu', function () {
    $production = array_filter(app(MessageTemplates::class)->all(), fn ($template) => str_starts_with($template::class, 'App\\'));

    expect(array_map(fn ($template) => $template->name(), array_values($production)))->toEqualCanonicalizing(array_keys(templateAreaTable()));
});
