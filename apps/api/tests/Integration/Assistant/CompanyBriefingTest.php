<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Tool;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\ResendJudgment\Resend\ResendMessageTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
use App\Domain\Assistant\Tools\WakeSubject\WakeSubjectTool;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\BriefingTurns;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Porada ráno a večer nad firmou, část B: co porada dělá (#263, ADR 0044), šev 3 s fake modelem nad podnětem
 * `clock` nad firmou:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | ranní podnět `clock`, model pošle `notify_tradesman` | oznámení je kartou v rozhovoru vlastníka, tah zapíše `acted`, zákazníkovi nic neodejde |
 * | porada zavolá `ask_for_decision` | karta `question` v rozhovoru vlastníka, zákazníkovi nic neodejde |
 * | porada zavolá `send_customer_template` (#227) | odmítnuto, firma zákazníka subjektu nemá; zákazníkovi nic neodejde |
 * | porada zavolá `wake_subject` na místnost | podnět `event` `briefing:{turn_id}:{room}` a probuzený tah nad místností; podruhé i s jinou velikostí písmen nic |
 * | podnět stráž nepustí (tvrdý strop) | podnět je založený, text říká, že zamyšlení přijde později |
 * | `wake_subject` na neexistující místnost, zakázku jiné firmy, nebo na firmu samu | chyba nástroje, žádný podnět |
 * | tah Hlídače nad místností zavolá `wake_subject` | chyba nástroje, žádný podnět (smyčka mezi subjekty) |
 * | karta z porady dostala krok deníku | krok je v další složce firmy (`what_you_did`) |
 *
 * „Teď“ je pondělí 9. 11. 2026 7:30.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 07:30'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

afterEach(fn () => Turns::repairInserts());

/** @return list<Proposal> */
function briefingCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->orderBy('created_at')->get()->all());
}

it('ranní porada pošle přehled oznámením do rozhovoru vlastníka, tah rozhodl a zákazníkovi nic neodejde', function () {
    $a = Appointments::scene();
    BriefingTurns::start($a->company);
    $model = FakeModel::swap([Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Dnes nic nehoří.'], id: 'call_overview'), Reply::withText('Hotovo.')]);

    BriefingTurns::run($a->company);

    [$card] = briefingCards($a->company);
    $decisions = CompanyContext::run($a->company->id, fn () => AssistantDecision::query()->get()->all());
    $envelope = json_decode(Turns::inputsOf($model->prompts()[0]), true)[0];
    expect($card->type)->toBe('notice')
        ->and([$card->subject_type, $card->subject_id])->toBe(['conversation', $a->workerId])
        ->and($card->payload)->toBe(['text' => 'Dnes nic nehoří.'])
        ->and($envelope)->toMatchArray(['source' => 'cue', 'kind' => 'clock', 'source_ref' => 'briefing:morning:2026-11-09'])
        ->and($model->prompts()[0]->system)->toContain('Složka: co víš')->toContain('"company_name":"Hájek podlahy"')
        ->and($decisions)->toHaveCount(1)
        ->and([$decisions[0]->kind, $decisions[0]->subject_type, $decisions[0]->proposal_id])->toBe([DecisionKind::Acted, 'company', $card->id])
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(NotifyTradesmanTool::NOTIFIED)
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('wake_subject na člověka založí podnět event se zdrojem briefing:{tah}:{místnost} a probudí tah nad ním, podruhé nic', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    BriefingTurns::start($a->company);
    $model = FakeModel::swap([
        Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'room', 'subject_id' => $room], id: 'call_wake'),
        Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'room', 'subject_id' => $room], id: 'call_again'),
        ReplyTurns::silent(),
    ]);

    BriefingTurns::run($a->company);

    [$turn] = Turns::all($a->company);
    $cues = CompanyContext::run($a->company->id, fn () => AssistantCue::ofSubject('room', $room)->get()->all());
    expect($cues)->toHaveCount(1)
        ->and([$cues[0]->kind, $cues[0]->source_ref])->toBe([CueKind::Event, "briefing:{$turn->id}:{$room}"])
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(WakeSubjectTool::WOKEN)
        ->and(ReplyTurns::results($model)[1][0])->toStartWith(WakeSubjectTool::ALREADY)
        ->and(briefingCards($a->company))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'room' && $job->subjectId === $room);
});

it('wake_subject na neexistující místnost nebo zakázku jiné firmy: chyba nástroje a žádný podnět', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(Companies::create('Novák střechy'));
    BlindFake::knows($missing = (string) Str::uuid7(), 'test chyby: místnost, která neexistuje; fake ji posílá schválně');
    BlindFake::knows($b->jobId, 'test izolace: zakázka jiné firmy, kterou porada nemá odkud znát; fake ji posílá schválně');
    BriefingTurns::start($a->company);
    $model = FakeModel::swap([
        Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'room', 'subject_id' => $missing], id: 'call_missing'),
        Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'job', 'subject_id' => $b->jobId], id: 'call_foreign'),
        ReplyTurns::silent(),
    ]);

    BriefingTurns::run($a->company);

    $cues = CompanyContext::run($a->company->id, fn () => AssistantCue::query()->where('kind', CueKind::Event)->get()->all());
    expect(ReplyTurns::results($model)[0][0])->toStartWith(WakeSubjectTool::NOT_FOUND)
        ->and(ReplyTurns::results($model)[1][0])->toStartWith(WakeSubjectTool::NOT_FOUND)
        ->and(array_column(ReplyTurns::results($model), 1))->toBe([true, true])
        ->and($cues)->toBe([]);
});

it('wake_subject: stejná místnost s jinou velikostí písmen je tentýž podnět', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    BriefingTurns::start($a->company);
    $model = FakeModel::swap([
        Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'room', 'subject_id' => $room], id: 'call_lower'),
        Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'room', 'subject_id' => strtoupper($room)], id: 'call_upper'),
        ReplyTurns::silent(),
    ]);

    BriefingTurns::run($a->company);

    expect(ReplyTurns::results($model)[1][0])->toStartWith(WakeSubjectTool::ALREADY)
        ->and(CompanyContext::run($a->company->id, fn () => AssistantCue::ofSubject('room', $room)->count()))->toBe(1);
});

it('wake_subject na firmu samu: chyba vstupu nástroje a žádný podnět', function () {
    $a = Appointments::scene();
    BlindFake::knows($a->company->id, 'test chyby: firmu jako subjekt nástroj nepřijímá; fake posílá id firmy schválně');
    BriefingTurns::start($a->company);
    $model = FakeModel::swap([
        Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'company', 'subject_id' => $a->company->id], id: 'call_company'),
        ReplyTurns::silent(),
    ]);

    BriefingTurns::run($a->company);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(ToolInputStep::INVALID_INPUT)
        ->and(CompanyContext::run($a->company->id, fn () => AssistantCue::query()->where('kind', CueKind::Event)->count()))->toBe(0);
});

it('tah Hlídače nad místností wake_subject nesmí: chyba nástroje a žádný podnět, mezi subjekty se nic nezacyklí', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $other = $a->otherCustomer();
    $otherRoom = Dossiers::room($a->company, $other->customerId);
    BlindFake::knows($otherRoom, 'test chyby: místnost jiného zákazníka v tahu Hlídače nad touto místností; fake ji posílá schválně, wake_subject smí jen porada');
    CompanyActions::run($a->company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $model = FakeModel::swap([
        Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'room', 'subject_id' => $otherRoom], id: 'call_loop'),
        ReplyTurns::silent(),
    ]);

    Turns::run($a->company, $room, AssistantMode::Watcher);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(WakeSubjectTool::ONLY_BRIEFING)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(CompanyContext::run($a->company->id, fn () => AssistantCue::ofSubject('room', $otherRoom)->count()))->toBe(0);
});

it('podnět, který stráž nepustí (tvrdý strop útraty), je založený a text neslibuje zamyšlení hned', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    BriefingTurns::start($a->company);
    $model = FakeModel::swap([
        function () use ($a): Reply {
            CompanySpends::spentToday($a->company, 300);

            return Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'room', 'subject_id' => Dossiers::room($a->company, $a->customerId)], id: 'call_hard');
        },
        ReplyTurns::silent(),
    ]);

    BriefingTurns::run($a->company);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(WakeSubjectTool::LATER)
        ->and(CompanyContext::run($a->company->id, fn () => AssistantCue::ofSubject('room', $room)->count()))->toBe(1);
    Queue::assertNotPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'room');
});

it('porada se zeptá otázkou do rozhovoru vlastníka a zákazníkovi nic neodejde', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    BriefingTurns::start($a->company);
    $model = FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám Novákovým potvrdit čtvrtek?'], id: 'call_ask'),
        Reply::withText('Hotovo.'),
    ]);

    BriefingTurns::run($a->company);

    [$card] = briefingCards($a->company);
    expect($card->type)->toBe('question')
        ->and([$card->subject_type, $card->subject_id])->toBe(['conversation', $a->workerId])
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($a->company, $room))->toBe([])
        ->and(Turns::handoffs($a->company))->toBe([]);
});

it('porada zavolá send_customer_template: odmítnuto a zákazníkovi nic neodejde (#227)', function () {
    $a = Appointments::scene();
    $appointment = $a->agreed(Appointments::slot('2026-11-10 09:00'));
    // Tah porady se zakládá v čase testu (hodiny databáze necestují): jen tak je termín „zítra“ ve složce porady.
    TimeTravel::to($this, '2026-11-09 07:30');
    BriefingTurns::start($a->company);
    $model = FakeModel::swap([
        Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => TomorrowConfirmTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_send'),
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Zítra v 9:00 jste u Nováků.'], id: 'call_overview'),
        Reply::withText('Hotovo.'),
    ]);

    BriefingTurns::run($a->company);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(SendCustomerTemplateTool::NO_CUSTOMER)
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('krok deníku ke kartě z porady je v další složce firmy', function () {
    $a = Appointments::scene();
    BriefingTurns::start($a->company);
    FakeModel::swap([Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Dnes nic nehoří.'], id: 'call_notice'), Reply::withText('Hotovo.')]);
    BriefingTurns::run($a->company);
    [$card] = briefingCards($a->company);
    app(Steps::class)->record(Actor::system($a->company->id), new RecordStep(StepKind::Did, proposalId: $card->id), 'test:card-step');

    $dossier = Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id);

    expect(array_column($dossier['what_you_did'], 'kind'))->toContain('did');
});

it('wake_subject probudí jen vlastní podnět hned, starší čekající podnět téhož subjektu nechá plánovači', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    BriefingTurns::start($a->company);
    $older = (string) CompanyActions::run($a->company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->subMinutes(5)->toIso8601ZuluString('microsecond'), '2026-11-09'))->data['cue_id'];
    FakeModel::swap([Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'room', 'subject_id' => $room], id: 'call_wake'), ReplyTurns::silent()]);

    BriefingTurns::run($a->company);

    $cues = CompanyContext::run($a->company->id, fn () => AssistantCue::ofSubject('room', $room)->get()->keyBy('id'));
    $woken = $cues->first(fn (AssistantCue $cue) => str_starts_with($cue->source_ref, 'briefing:'));
    expect($cues)->toHaveCount(2)
        ->and($woken?->wake_requested_at)->not->toBeNull()
        ->and($cues[$older]->wake_requested_at)->toBeNull();
});

it('událost, kterou typ označí za podnět, probudí tah nad místností hned, přes konzumenta podnětů', function () {
    $a = Appointments::scene();
    app(EventConsumers::class)->run();
    Queue::fake([RunAssistantTurn::class]);
    $room = Dossiers::room($a->company, $a->customerId);

    $a->held($a->tradesman(), Appointments::slot('2026-11-11 09:00'));
    app(EventConsumers::class)->run();

    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->subjectType, $job->subjectId, $job->mode] === ['room', $room, AssistantMode::Watcher]);
});

it('ranní porada v úsporném režimu z útraty začne nad tvrdým stropem: zprávu zákazníkovi mezi nástroji nemá (#196)', function () {
    $a = Appointments::scene();
    CompanyActions::run($a->company, SwitchReducedMode::enter(HardCapReason::NAME));
    BriefingTurns::start($a->company);
    $model = FakeModel::swap([ReplyTurns::silent()]);

    BriefingTurns::run($a->company);

    $tools = array_map(fn (Tool $tool) => $tool->name, $model->prompts()[0]->tools);
    expect(CompanyContext::run($a->company->id, fn () => app(SpendingCap::class)->state($a->company->id)))->toBe(SpendingCapState::Hard)
        ->and($tools)->not->toContain(SendCustomerTemplateTool::NAME)
        ->and($tools)->not->toContain(ResendMessageTool::NAME)
        ->and($tools)->toContain(AskForDecisionTool::NAME, NotifyTradesmanTool::NAME, StaySilentTool::NAME)
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('ranní porada dostane ve složce, co Bára o firmě už ví (#76, první ráno)', function () {
    $a = Appointments::scene();
    BriefingTurns::start($a->company);
    $model = FakeModel::swap([Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Je to naše první ráno, zatím nic nečeká.'], id: 'call_first_morning'), Reply::withText('Hotovo.')]);

    BriefingTurns::run($a->company);

    expect($model->prompts()[0]->system)->toContain('"known_so_far":{"company_details":null,"ico":false,"price_list_items":0,"people":')
        ->and(briefingCards($a->company))->toHaveCount(1)
        ->and(RecordingOutbound::$sent)->toBe([]);
});
