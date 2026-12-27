<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Tool;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\AlternativeSlots\AlternativeSlotsTool;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\ChangeJobStatus\Watcher\ChangeJobStatusOnAnswerTool;
use App\Domain\Assistant\Tools\ChangePriceListItemPrice\ChangePriceListItemPriceTool;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Assistant\Tools\EnquiryBrief\Tradesman\UpdateJobBriefTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\OfferAccess\OfferAccessTool;
use App\Domain\Assistant\Tools\OfferAccountantPack\OfferAccountantPackTool;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\ProposeCollisionResolutionTool;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\RecordPayment\Watcher\RecordPaymentOnAnswerTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\ResendJudgment\Resend\ResendMessageTool;
use App\Domain\Assistant\Tools\ResendJudgment\Withdraw\WithdrawMessageTool;
use App\Domain\Assistant\Tools\RevisitAt\RevisitAtTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\Tools\WakeSubject\WakeSubjectTool;
use App\Domain\Assistant\Tools\WeekSchedule\WeekScheduleTool;
use App\Domain\Assistant\Tools\WithdrawProposal\Watcher\WithdrawOwnProposalTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Stráže myšlení nad stropy útraty (#1137, rodič #196, ADR 0044), šev 3 s fake modelem a skutečným portem
 * stropu nad útratou firmy (měkký strop od 100 Kč, tvrdý od 300 Kč):
 *
 * | Situace | Výsledek |
 * |---|---|
 * | měkký strop, lhůta termínu čekajícího na zákazníka (#231) | tah po dávce pošle připomínku ze šablony, zákazníkovi odejde |
 * | měkký strop, podnět místnosti | tah po dávce 30 minut položí otázku řemeslníkovi |
 * | tvrdý strop, podnět místnosti | model se nevolá, podnět čeká na ranní poradu, zákazník nic |
 * | tah přejde přes tvrdý strop | Hlídač má jen pevný seznam nástrojů, zákazník nic |
 * | tah přejde přes tvrdý strop a chce poslat šablonu (#227) nebo vlastní text (#1281) zákazníkovi | odmítnuto, zákazník nic, kontrola textu se nevolá |
 * | tah začne nad tvrdým stropem (#196) | šablona, vlastní text ani opětovné odeslání zákazníkovi se mu nenabízí (přes tah: `CompanyBriefingTest`) |
 *
 * Seskupení podnětů a večerní poradu nad měkkým stropem hlídá `CueCapsTest`. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

/** Podnět `event` nad místností teď. */
function cappedCue(Company $company, string $room): string
{
    return CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())))->data['cue_id'];
}

/** Stav stropu útraty firmy ze skutečného portu: předpoklad testu, ne jen nastavená útrata. */
function capStateOf(Company $company): SpendingCapState
{
    return CompanyContext::run($company->id, fn () => app(SpendingCap::class)->state($company->id));
}

function cappedCueOf(Company $company, string $id): AssistantCue
{
    return CompanyContext::run($company->id, fn () => AssistantCue::query()->findOrFail($id));
}

it('měkký strop: podnět lhůty termínu vezme tah po dávce a připomínka ze šablony zákazníkovi odejde', function () {
    GrantedAreas::install(granted: true);
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    CompanySpends::spentToday($scene->company, 100);
    expect(capStateOf($scene->company))->toBe(SpendingCapState::Soft);
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));

    Appointments::timers();
    // Podnět, který by z `appointment.hold_expiring` založil spouštěč podnětů (ten v testu čte jen nové události).
    $cue = cappedCue($scene->company, $room);
    expect($scene->events('appointment.hold_expiring'))->toHaveCount(1)
        ->and(cappedCueOf($scene->company, $cue)->due_at->equalTo(now()->addMinutes(30)))->toBeTrue();
    $this->travelTo(now()->addMinutes(30));
    FakeModel::swap([
        Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => ReminderTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $id]]], id: 'call_reminder'),
        ReplyTurns::silent(),
    ]);
    Turns::run($scene->company, $room, AssistantMode::Watcher);

    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::template(RecordingOutbound::$sent[0]['message']))->toBe(ReminderTemplate::NAME);
});

it('měkký strop: tah po dávce 30 minut položí otázku řemeslníkovi', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    CompanySpends::spentToday($company, 100);
    expect(capStateOf($company))->toBe(SpendingCapState::Soft);
    $cue = cappedCue($company, $room);
    $model = FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník čeká na termín opravy baterie, mám mu nabídnout čtvrtek?'], id: 'call_ask'),
        Reply::withText('Zeptala jsem se.'),
    ]);

    Turns::run($company, $room, AssistantMode::Watcher);
    expect($model->prompts())->toBe([])
        ->and(cappedCueOf($company, $cue)->due_at->equalTo(now()->addMinutes(30)))->toBeTrue();

    $this->travelTo(now()->addMinutes(30));
    Turns::run($company, $room, AssistantMode::Watcher);
    $question = CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'question')->value('payload'));

    expect($model->prompts())->toHaveCount(2)
        ->and(cappedCueOf($company, $cue)->status)->toBe(CueStatus::Thought)
        ->and(json_decode((string) $question, true))->toBe(['kind' => 'text', 'text' => 'Zákazník čeká na termín opravy baterie, mám mu nabídnout čtvrtek?', 'topic_kind' => 'other'])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('tvrdý strop: myslící tah model nevolá, podnět čeká na ranní poradu a zákazník nic nedostane', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    CompanySpends::spentToday($company, 300);
    expect(capStateOf($company))->toBe(SpendingCapState::Hard);
    $cue = cappedCue($company, $room);
    $model = FakeModel::swap([ReplyTurns::call('Dobrý den, opravu baterie zvládneme ve čtvrtek.')]);

    Turns::run($company, $room, AssistantMode::Watcher);
    $briefing = cappedCueOf($company, (string) cappedCueOf($company, $cue)->merged_into);

    expect($model->prompts())->toBe([])
        ->and($briefing->source_ref)->toBe('briefing:morning:2026-11-10')
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($company, $room))->toBe([]);
});

it('Hlídač má jen pevný seznam nástrojů, takže ani tah, který přejde přes tvrdý strop, zákazníkovi nic nepošle', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    cappedCue($company, $room);
    $model = FakeModel::swap([
        function (Prompt $prompt) use ($company): Reply {
            CompanySpends::spentToday($company, 300);

            return ReplyTurns::call('Dobrý den, opravu baterie zvládneme ve čtvrtek.');
        },
        ReplyTurns::silent(),
    ]);

    Turns::run($company, $room, AssistantMode::Watcher);

    // Nový nástroj Hlídače je vědomé rozhodnutí o tvrdém stropu: nad ním myslící tah nepředá #36 žádnou
    // zprávu zákazníkovi (zakladatel u #196). Novou zprávu zákazníkovi `send_customer_template` (#227) nad tvrdým
    // stropem odmítne (test níž); nabídne se jen tahu, který začal pod stropem. Vlastní text `write_customer` (#1281) stejně.
    // Otázka a oznámení řemeslníkovi (#1157) nad tvrdým stropem smí: jdou řemeslníkovi, ne zákazníkovi.
    // Vyvolání zamyšlení `wake_subject` (#263) smí taky: založí jen podnět, zákazníkovi nic nejde.
    // Zápis poptávky `update_job_brief` (#1197 část 2B) smí taky: je to poznámka firmy, zákazníkovi nic nejde.
    // Návrh řešení srážky `propose_collision_resolution` (#352) smí taky: založí jen kartu řemeslníkovi, zákazníkovi nic.
    // Stažení vlastní karty `withdraw_own_proposal` (#1171) smí taky: věta jde řemeslníkovi, zákazníkovi nic.
    // Stav zakázky z odpovědi řemeslníka `change_job_status_on_answer` (#1914) smí taky: zákazníkovi nic nejde.
    // Karta platby z odpovědi řemeslníka `record_payment_on_answer` (#1520) smí taky: jen karta řemeslníkovi, zákazníkovi nic.
    // Změna ceny v ceníku `change_price_list_item_price` (#1224) smí taky: položí jen kartu „Změnit v ceníku?“ řemeslníkovi, zákazníkovi nic nejde.
    // Čtení kalendáře `get_day_schedule`, `get_week_schedule` (#1171) smí taky: jen čte, blok Hlídač nikomu nepředá.
    // Jiné volné časy `alternative_slots` (#231 část 4) smí taky: jen čte kalendář, zákazníkovi nic nejde.
    // Drobnost `remember` s původem observed (#1221) smí taky: zákazník ji nikdy neslyší, zákazníkovi nic nejde.
    // Nabídka dohody s důkazem `propose_rule` (#1214) smí taky: položí jen kartu řemeslníkovi, zákazníkovi nic nejde.
    // Nabídka přístupu `offer_access` (#1634) smí taky: položí jen kartu „Povolit / Teď ne“ řemeslníkovi, zákazníkovi nic nejde.
    // Nabídka balíku účetní `offer_accountant_pack` (#2442) smí taky: položí jen kartu nebo oznámení řemeslníkovi, zákazníkovi ani účetní nic nejde.
    // Úsudek nad „Poslat znovu?“ (#199): `withdraw_message` nic neposílá; `resend_message` se nabízí jen tahu, který
    // začal pod stropem, a nad tvrdým stropem provedení odmítne a zpráva zůstane neodeslaná (`ResendJudgmentTurnTest`).
    expect(array_map(fn (TurnTool $tool) => $tool->name(), app(TurnTools::class)->forMode(AssistantMode::Watcher)))->toEqualCanonicalizing([
        AskForDecisionTool::NAME, NotifyTradesmanTool::NAME, GetRecordTool::NAME, ListRecordsTool::NAME, SearchRecordsTool::NAME, StaySilentTool::NAME, RevisitAtTool::NAME, UpdateJobBriefTool::NAME, WakeSubjectTool::NAME,
        DayScheduleTool::NAME, WeekScheduleTool::NAME, WithdrawOwnProposalTool::NAME, ResendMessageTool::NAME, WithdrawMessageTool::NAME, ProposeCollisionResolutionTool::NAME, SendCustomerTemplateTool::NAME, WriteCustomerTool::NAME, RememberTool::NAME, AlternativeSlotsTool::NAME, ProposeRuleTool::NAME,
        ChangeJobStatusOnAnswerTool::NAME, RecordPaymentOnAnswerTool::NAME, ChangePriceListItemPriceTool::NAME,
        OfferAccessTool::NAME, OfferAccountantPackTool::NAME,
    ])
        ->and(capStateOf($company))->toBe(SpendingCapState::Hard)
        ->and($model->prompts())->toHaveCount(2)
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($company, $room))->toBe([])
        ->and(Turns::handoffs($company))->toBe([]);
});

it('tah, který přejde přes tvrdý strop, zprávu zákazníkovi nepošle: nástroj ji odmítne (#227, #1281)', function (string $tool, array $input) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    cappedCue($company, $room);
    $model = FakeModel::swap([
        function (Prompt $prompt) use ($company, $tool, $input): Reply {
            CompanySpends::spentToday($company, 300);

            return Reply::withToolCall($tool, $input, id: 'call_send');
        },
        ReplyTurns::silent(),
    ]);

    Turns::run($company, $room, AssistantMode::Watcher);

    // Tah začal pod stropem, takže nástroj dostal a má ho až do konce (`ConditionalOffer`). Kontrola vlastního textu
    // se nevolá: model dostal jen dvě volání tahu.
    expect(array_map(fn (Tool $tool) => $tool->name, $model->prompts()[0]->tools))->toContain($tool)
        ->and(capStateOf($company))->toBe(SpendingCapState::Hard)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(TemplateGuards::OVER_CAP)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and($model->prompts())->toHaveCount(2)
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($company, $room))->toBe([]);
})->with([
    'šablona' => [SendCustomerTemplateTool::NAME, ['template_id' => ReceiptConfirmationTemplate::NAME, 'claims' => []]],
    'vlastní text' => [WriteCustomerTool::NAME, ['text' => 'Poslal jste už ty fotky?', 'topic' => 'messages']],
]);

it('tahu Hlídače, který začne nad tvrdým stropem, se šablona, vlastní text ani opětovné odeslání zákazníkovi nenabízí; pod ním a nad měkkým ano (#196)', function (int $crowns, SpendingCapState $state, bool $offered) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    if ($crowns > 0) {
        CompanySpends::spentToday($company, $crowns);
    }
    $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Watcher, RoomTurnSubject::NAME, $room, null, null, 'test-1', CarbonImmutable::now());

    $names = CompanyContext::run($company->id, fn () => array_map(fn (TurnTool $tool) => $tool->name(), app(TurnTools::class)->forTurn($turn)));

    expect(capStateOf($company))->toBe($state)
        ->and(in_array(SendCustomerTemplateTool::NAME, $names, true))->toBe($offered)
        ->and(in_array(WriteCustomerTool::NAME, $names, true))->toBe($offered)
        ->and(in_array(ResendMessageTool::NAME, $names, true))->toBe($offered)
        ->and($names)->toContain(AskForDecisionTool::NAME, NotifyTradesmanTool::NAME, StaySilentTool::NAME);
})->with([
    'pod stropem' => [0, SpendingCapState::Below, true],
    'měkký strop' => [100, SpendingCapState::Soft, true],
    'tvrdý strop' => [300, SpendingCapState::Hard, false],
]);
