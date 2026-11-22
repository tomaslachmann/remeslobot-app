<?php

use App\Domain\Actions\Risk\RiskClasses;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Appointments\Releases\ApologyTwoSlotsTemplate;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffers;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\PromisingTemplateOffer;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Šablona z myšlení podle oblasti samostatnosti (#227 část 2a): zařazení nese modul šablony (`area()`, zakladatel
 * 5. 11. 2026: „Zařazení se proto bere z modulu šablony“), brána slibující šablonu rozhodne třídou rizika oblasti.
 * Šev 3 s fake modelem nad podnětem místnosti; povolení oblasti dává `GrantedAreas` místo samostatnosti (#58).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | neutrální šablona, bez povolení | brána „proveď“, na oblast se neptá |
 * | slibující šablona (oblast `appointments`), bez povolení | brána „navrhni“, nikdy „proveď“; karta zatím nevznikne (2b), zákazníkovi nic |
 * | slibující šablona, oblast povolená | brána „proveď a oznam“; nástroj ji do 2b odmítne (`PROMISES`), zákazníkovi nic |
 * | slibující šablona, oblast povolená jen pro tohoto / jiného zákazníka | „proveď a oznam“ / „navrhni“ |
 * | slibující šablona, povolená jen jiná oblast | brána „navrhni“ |
 * | každá nabídka katalogu | má šablonu v registru šablon |
 * | zařazení šablon | neutrální bez oblasti, potvrzený termín a „ozvu se do …“ v termínech, šablona bez zařazení ve zprávách |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

/** Myslící tah nad místností `$room`, který pošle šablonu `$template` a pak mlčí; vrátí model tahu. @param list<array{kind: string, id: string}> $claims */
function areaTurn(Company $company, string $room, string $template, array $claims = []): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => $template, 'claims' => $claims], id: 'call_area'), ReplyTurns::silent()]);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/**
 * Rozhodnutí brány o volání šablony v tahu (kroky `gate_decision` nástroje `send_customer_template`); `stay_silent`
 * ze `ReplyTurns::silent()` po chybovém výsledku sem nepatří.
 *
 * @return list<string>
 */
function areaDecisions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('assistant_turn_steps')->where('tool_name', SendCustomerTemplateTool::NAME)
        ->whereNotNull('gate_decision')->orderBy('created_at')->orderBy('seq')->pluck('gate_decision')->map(fn (string $decision) => "gate_decision:{$decision}")->all());
}

/** @return list<Proposal> */
function areaCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->get()->all());
}

it('neutrální šablona bez povolení: brána „proveď“ a na oblast se neptá', function () {
    GrantedAreas::install();
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));

    areaTurn($scene->company, $room, TomorrowConfirmTemplate::NAME, [['kind' => 'appointment', 'id' => $appointment]]);

    expect(areaDecisions($scene->company))->toBe(['gate_decision:execute'])
        ->and(GrantedAreas::$asked)->not->toContain(AppointmentsArea::class)
        ->and(RecordingOutbound::$sent)->toHaveCount(1);
});

it('slibující šablona bez povolení oblasti: brána „navrhni“, nikdy „proveď“, a zákazníkovi nic', function () {
    GrantedAreas::install();
    PromisingTemplateOffer::register();
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    $model = areaTurn($company, $room, StillConfirmingTemplate::NAME);

    expect(areaDecisions($company))->toBe(['gate_decision:propose'])
        ->and(GrantedAreas::$asked)->toContain(AppointmentsArea::class)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(areaCards($company))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('slibující šablona s povolenou oblastí: brána „proveď a oznam“, nástroj ji do části 2b odmítne', function () {
    GrantedAreas::install(true, onlyType: AppointmentsArea::class);
    PromisingTemplateOffer::register();
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    $model = areaTurn($company, $room, StillConfirmingTemplate::NAME);

    expect(areaDecisions($company))->toBe(['gate_decision:execute_and_notify'])
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(SendCustomerTemplateTool::PROMISES, StillConfirmingTemplate::NAME))
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('slibující šablona s oblastí povolenou jen pro jednoho zákazníka: rozsah platí i pro typ oblasti', function (bool $forThisCustomer, string $decision) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $customer = (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room));
    GrantedAreas::install(true, onlyFor: $forThisCustomer ? $customer : (string) Str::uuid7(), onlyType: AppointmentsArea::class);
    PromisingTemplateOffer::register();

    areaTurn($company, $room, StillConfirmingTemplate::NAME);

    expect(areaDecisions($company))->toBe([$decision])
        ->and(GrantedAreas::$scopes)->toContain($customer);
})->with([
    'povolená pro tohoto zákazníka' => [true, 'gate_decision:execute_and_notify'],
    'povolená pro jiného zákazníka' => [false, 'gate_decision:propose'],
]);

it('slibující šablona, povolená jen jiná oblast: brána „navrhni“', function () {
    GrantedAreas::install(true, onlyType: MessagesArea::class);
    PromisingTemplateOffer::register();
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    areaTurn($company, $room, StillConfirmingTemplate::NAME);

    expect(areaDecisions($company))->toBe(['gate_decision:propose'])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('každá nabídka katalogu myšlení má šablonu v registru šablon (review #1278 L4)', function () {
    $offers = app(TemplateOffers::class)->all();

    expect($offers)->not->toBe([]);
    foreach ($offers as $offer) {
        expect(app(MessageTemplates::class)->get($offer->name())->name())->toBe($offer->name());
    }
});

it('zařazení šablony nese modul: oblast je typ se třídou rizika na potvrzení', function (string $template, ?string $area) {
    expect(app($template)->area())->toBe($area);
    if ($area !== null) {
        expect(array_map(fn ($class) => $class->name(), app(RiskClasses::class)->of($area)))->toBe(['confirm_until_granted']);
    }
})->with([
    'připomenutí domluveného termínu' => [TomorrowConfirmTemplate::class, null],
    'zpráva o přijetí' => [ReceiptConfirmationTemplate::class, null],
    'omluva se dvěma časy' => [ApologyTwoSlotsTemplate::class, null],
    'potvrzený termín' => [AppointmentConfirmedTemplate::class, AppointmentsArea::class],
    '„ozvu se do …“' => [StillConfirmingTemplate::class, AppointmentsArea::class],
    'šablona bez zařazení (upomínka)' => [ReminderTemplate::class, MessagesArea::class],
]);
