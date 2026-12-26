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
use App\Domain\Rooms\Outbound\TemplateAreas\MessageReceipts\MessageReceiptsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Šablona z myšlení podle oblasti samostatnosti (#227 část 2a): zařazení nese modul šablony (`area()`, zakladatel
 * 5. 11. 2026: „Zařazení se proto bere z modulu šablony“), brána šablonu s oblastí rozhodne třídou rizika oblasti.
 * Šev 3 s fake modelem nad podnětem místnosti; povolení oblasti dává `GrantedAreas` místo samostatnosti (#58).
 * Slibující šablona je „ozvu se do …“ k termínu, který si zákazník podržel a čeká na řemeslníka.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | připomenutí domluveného termínu (nic neslibuje), bez povolení | brána „navrhni“, karta, zákazníkovi nic (#56) |
 * | slibující šablona (oblast `appointments`), bez povolení | brána „navrhni“, nikdy „proveď“; karta `customer_reply` (podrobně `WatcherTemplateCardsTest`), zákazníkovi nic |
 * | slibující šablona, oblast povolená | brána „proveď a oznam“, zpráva odejde (oznámení hlídá `WatcherTemplateNoticeTest`) |
 * | slibující šablona, oblast povolená jen pro tohoto / jiného zákazníka | „proveď a oznam“ / „navrhni“ |
 * | slibující šablona, povolená jen jiná oblast | brána „navrhni“ |
 * | každá nabídka katalogu | má šablonu v registru šablon |
 * | zařazení šablon | všechny o termínu v termínech, zpráva o přijetí ve vlastní oblasti, upomínka výslovně ve zprávách (#1613) |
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

/** @return list<Proposal> karty a oznámení z tahu (bez karty podržení termínu ze scény) */
function areaCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->whereNotNull('turn_id')->get()->all());
}

/**
 * Myslící tah nad místností zákazníka, který si podržel termín, s „ozvu se do …“ k tomu termínu; povolení oblasti
 * nastaví `$grant` až se zákazníkem ze scény. Vrátí firmu a model tahu.
 *
 * @param  Closure(string): void  $grant  dostane ID zákazníka
 * @return array{Company, FakeModel}
 */
function promisingTurn(Closure $grant): array
{
    $scene = Appointments::scene();
    $appointment = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
    $grant($scene->customerId);

    return [$scene->company, areaTurn($scene->company, $room, StillConfirmingTemplate::NAME, [['kind' => 'appointment', 'id' => $appointment]])];
}

it('šablona o termínu, která nic neslibuje, bez povolení oblasti: brána „navrhni“, karta a zákazníkovi nic (#56)', function () {
    GrantedAreas::install();
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));

    areaTurn($scene->company, $room, TomorrowConfirmTemplate::NAME, [['kind' => 'appointment', 'id' => $appointment]]);

    expect(areaDecisions($scene->company))->toBe(['gate_decision:propose'])
        ->and(GrantedAreas::$asked)->toContain(AppointmentsArea::class)
        ->and(array_map(fn (Proposal $card) => $card->payload['command']['type'], areaCards($scene->company)))->toBe(['customer_reply'])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('slibující šablona bez povolení oblasti: brána „navrhni“, nikdy „proveď“, karta a zákazníkovi nic', function () {
    [$company] = promisingTurn(fn () => GrantedAreas::install());

    expect(areaDecisions($company))->toBe(['gate_decision:propose'])
        ->and(GrantedAreas::$asked)->toContain(AppointmentsArea::class)
        ->and(array_map(fn (Proposal $card) => $card->payload['command']['type'], areaCards($company)))->toBe(['customer_reply'])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('slibující šablona s povolenou oblastí: brána „proveď a oznam“ a zpráva odejde', function () {
    [$company] = promisingTurn(fn () => GrantedAreas::install(true, onlyType: AppointmentsArea::class));

    expect(areaDecisions($company))->toBe(['gate_decision:execute_and_notify'])
        ->and(array_map(fn (array $sent) => RecordingOutbound::template($sent['message']), RecordingOutbound::$sent))->toBe([StillConfirmingTemplate::NAME]);
});

it('slibující šablona s oblastí povolenou jen pro jednoho zákazníka: rozsah platí i pro typ oblasti', function (bool $forThisCustomer, string $decision) {
    $customer = null;
    [$company] = promisingTurn(function (string $person) use ($forThisCustomer, &$customer) {
        $customer = $person;
        GrantedAreas::install(true, onlyFor: $forThisCustomer ? $person : (string) Str::uuid7(), onlyType: AppointmentsArea::class);
    });

    expect(areaDecisions($company))->toBe([$decision])
        ->and(GrantedAreas::$scopes)->toContain($customer);
})->with([
    'povolená pro tohoto zákazníka' => [true, 'gate_decision:execute_and_notify'],
    'povolená pro jiného zákazníka' => [false, 'gate_decision:propose'],
]);

it('slibující šablona, povolená jen jiná oblast: brána „navrhni“', function () {
    [$company] = promisingTurn(fn () => GrantedAreas::install(true, onlyType: MessagesArea::class));

    expect(areaDecisions($company))->toBe(['gate_decision:propose'])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('každá nabídka katalogu myšlení má šablonu v registru šablon (review #1278 L4) a ta oblast: bez dohody neodejde (#56)', function () {
    $offers = app(TemplateOffers::class)->all();

    expect($offers)->not->toBe([]);
    foreach ($offers as $offer) {
        $template = app(MessageTemplates::class)->get($offer->name());
        expect($template->name())->toBe($offer->name())
            ->and($template->area())->not->toBeNull("Šablona {$template->name()} nemá oblast.");
    }
});

it('zařazení šablony nese modul: oblast je typ se třídou rizika na potvrzení', function (string $template, string $area) {
    expect(app($template)->area())->toBe($area)
        ->and(array_map(fn ($class) => $class->name(), app(RiskClasses::class)->of($area)))->toBe(['confirm_until_granted']);
})->with([
    'připomenutí domluveného termínu' => [TomorrowConfirmTemplate::class, AppointmentsArea::class],
    'zpráva o přijetí' => [ReceiptConfirmationTemplate::class, MessageReceiptsArea::class],
    'omluva se dvěma časy' => [ApologyTwoSlotsTemplate::class, AppointmentsArea::class],
    'potvrzený termín' => [AppointmentConfirmedTemplate::class, AppointmentsArea::class],
    '„ozvu se do …“' => [StillConfirmingTemplate::class, AppointmentsArea::class],
    'upomínka (testovací šablona, výslovně zprávy)' => [ReminderTemplate::class, MessagesArea::class],
]);
