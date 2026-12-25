<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReceiptConfirmation\ReceiptConfirmationOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TomorrowConfirm\TomorrowConfirmOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Myšlení píše zákazníkovi šablonou (#227 část 1/2, ADR 0044) s povolenou oblastí termínů, šev 3 s fake modelem
 * nad podnětem místnosti a šev 1 (odchozí zprávy jako záznam):
 *
 * | Situace | Výsledek |
 * |---|---|
 * | připomenutí s tvrzením domluveného termínu | jedna zpráva přes `CustomerOutbox`, `initiated_by = assistant`, s oznámením AI, bez ptaní |
 * | připomenutí s tvrzením termínu, který není domluvený (nebo je cizí) | odmítnuto, zákazníkovi nic |
 * | šablona o přijetí zprávy, řemeslníka se tah zeptal | zpráva odejde bez ptaní |
 * | potvrzení přijetí, o kterém řemeslník neví (nečeká karta ani otázka) | odmítnuto (`TRADESMAN_UNAWARE`) |
 * | zákazník napíše znovu po slibu, otázka nad zakázkou pořád čeká | druhé potvrzení neodejde (`NOTHING_TO_CONFIRM`) |
 * | tvrzení chybí nebo je dvakrát | odmítnuto (`CLAIMS`) |
 * | termín jiné zakázky téhož zákazníka v tahu nad zakázkou | odmítnuto (`NOT_AGREED`) |
 * | tah zrušený řemeslníkem | zákazníkovi nic |
 * | tah spadne po zařazení zprávy a obnoví se | jedna zpráva, rozhodnutí `acted` |
 * | dvě volání v jedné odpovědi | druhé odmítnuto bránou, odejde jedna zpráva |
 * | volný text bez `template_id` | odmítnuto bránou, zákazníkovi nic, krok tahu |
 * | „mluvím jen já“ | odmítnuto, `ask_for_decision` projde |
 *
 * Stejnou šablonu téhož dne, už potvrzenou zprávu, slib z dřívějška, zákaz kontaktu, čtvrtou zahájenou zprávu, zprávu
 * ve 20:00 a co se změní mezi zařazením a odesláním (termín, „mluvím jen já“) hlídá `WatcherTemplateLimitsTest` (skutečné
 * odchozí zprávy a hodiny databáze), tvrdý strop `WatcherSpendingCapTest`, slibující šablonu a bránu podle oblasti
 * `WatcherTemplateAreasTest`.
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
    GrantedAreas::install(granted: true, onlyType: AppointmentsArea::class);
});

/** Podnět `event` nad místností `$room` a myslící tah s odpověďmi `$replies`; vrátí model tahu. @param list<Reply|\Closure(Prompt): Reply> $replies */
function templateTurn(Company $company, string $room, array $replies): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap($replies);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/** @param list<array{kind: string, id: string}> $claims */
function templateCall(string $template, array $claims = [], string $id = 'call_send'): Reply
{
    return Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => $template, 'claims' => $claims], id: $id);
}

function sceneRoom(Appointments $scene): string
{
    return (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
}

/** @return list<AssistantDecision> */
function templateDecisions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantDecision::query()->get()->all());
}

/** @return list<Proposal> */
function templateCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->orderBy('created_at')->get()->all());
}

it('připomenutí domluveného termínu: jedna zpráva s původem assistant a oznámením AI, bez ptaní; řemeslník dostane oznámení (#56)', function () {
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    $room = sceneRoom($scene);

    templateTurn($scene->company, $room, [templateCall(TomorrowConfirmTemplate::NAME, [['kind' => 'appointment', 'id' => $appointment]])]);

    [$sent] = RecordingOutbound::$sent;
    [$decision] = templateDecisions($scene->company);
    $outbound = Turns::outbound($scene->company, $room);
    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::template($sent['message']))->toBe(TomorrowConfirmTemplate::NAME)
        ->and($sent['message']->initiatedBy)->toBe(InitiatedBy::Assistant)
        ->and($outbound)->toHaveCount(1)
        ->and($outbound[0]['body'])->toStartWith(AiDisclosure::text($sent['message']->persona))
        ->and($outbound[0]['body'])->toContain('s vámi počítáme')
        ->and(array_map(fn (Proposal $card) => [$card->type, $card->id], templateCards($scene->company)))->toBe([['notice', $decision->proposal_id]])
        ->and($decision->kind)->toBe(DecisionKind::Acted);
});

/** Myslící tah, který připomene termín `$appointment`; ověří, že ho nástroj odmítl a zákazník nic nedostal. */
function refusedReminder(Appointments $scene, string $appointment): void
{
    $model = templateTurn($scene->company, sceneRoom($scene), [templateCall(TomorrowConfirmTemplate::NAME, [['kind' => 'appointment', 'id' => $appointment]]), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(TomorrowConfirmOffer::NOT_AGREED, $appointment))
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(RecordingOutbound::$sent)->toBe([]);
}

it('připomenutí s termínem, který není domluvený termín zákazníka: odmítnuto a zákazníkovi nic', function (string $case) {
    $scene = Appointments::scene();
    $appointment = match ($case) {
        'nabídnutý' => $scene->held($scene->tradesman(), Appointments::slot('2026-11-10 09:00')),
        'cizí zákazník' => $scene->otherCustomer()->agreed(Appointments::slot('2026-11-10 09:00')),
    };
    if ($case === 'cizí zákazník') {
        BlindFake::knows($appointment, 'test chyby: termín jiného zákazníka, který složka této místnosti nemá; fake ho posílá schválně');
    }

    refusedReminder($scene, $appointment);
})->with(['nabídnutý', 'cizí zákazník']);

it('připomenutí s domluveným termínem, který už začal: odmítnuto a zákazníkovi nic', function (string $now) {
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-09 11:00'));
    $this->travelTo(Appointments::at($now));

    refusedReminder($scene, $appointment);
})->with(['začíná právě teď' => '2026-11-09 11:00', 'běží půl hodiny' => '2026-11-09 11:30']);

it('zpráva o přijetí: zákazník napsal, tah se zeptal řemeslníka a zpráva odejde bez ptaní, s oznámením (#56)', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    templateTurn($company, $room, [
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník chce opravit baterii, kdy můžeš?'], id: 'call_ask'),
        templateCall(ReceiptConfirmationTemplate::NAME),
    ]);

    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::template(RecordingOutbound::$sent[0]['message']))->toBe(ReceiptConfirmationTemplate::NAME)
        ->and(RecordingOutbound::$sent[0]['message']->initiatedBy)->toBe(InitiatedBy::Assistant)
        ->and(array_map(fn (Proposal $card) => $card->type, templateCards($company)))->toBe(['question', 'notice'])
        ->and(templateDecisions($company)[0]->kind)->toBe(DecisionKind::Acted);
});

it('zpráva o přijetí v tahu nad zakázkou: otázka nad zakázkou se počítá a zpráva odejde (review #1261 L2)', function () {
    $scene = Appointments::scene();
    Rooms::sms($scene->company, '777123456', 'Kdy přijdete?');
    CompanyActions::run($scene->company, new RecordCue('job', $scene->jobId, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník se ptá, kdy přijdeš. Kdy můžeš?'], id: 'call_ask'),
        templateCall(ReceiptConfirmationTemplate::NAME),
    ]);

    app(AssistantTurns::class)->run($scene->company->id, 'job', $scene->jobId, AssistantMode::Watcher);

    $questions = array_filter(templateCards($scene->company), fn (Proposal $card) => $card->type === 'question');
    expect(array_values(array_map(fn (Proposal $card) => $card->subject_type, $questions)))->toBe(['job'])
        ->and(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::template(RecordingOutbound::$sent[0]['message']))->toBe(ReceiptConfirmationTemplate::NAME);
});

it('slib z dřívějška kvůli otázce nad zakázkou: zákazník napíše znovu a druhé potvrzení přijetí neodejde (review #1261 L2)', function () {
    $scene = Appointments::scene();
    Rooms::sms($scene->company, '777123456', 'Kdy přijdete?');
    $jobTurn = function (string $day, array $replies) use ($scene): FakeModel {
        CompanyActions::run($scene->company, new RecordCue('job', $scene->jobId, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), $day));
        $model = FakeModel::swap($replies);
        app(AssistantTurns::class)->run($scene->company->id, 'job', $scene->jobId, AssistantMode::Watcher);

        return $model;
    };
    $jobTurn('2026-11-09', [Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník se ptá, kdy přijdeš. Kdy můžeš?'], id: 'call_ask'), templateCall(ReceiptConfirmationTemplate::NAME)]);
    // Další den (stejná šablona téhož dne by neodešla tak jako tak), otázka nad zakázkou pořád čeká.
    $this->travelTo(Appointments::at('2026-11-10 10:00'));
    Rooms::sms($scene->company, '777123456', 'Haló, ozvete se?');

    $model = $jobTurn('2026-11-10', [templateCall(ReceiptConfirmationTemplate::NAME, id: 'call_again'), ReplyTurns::silent()]);

    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(ReceiptConfirmationOffer::NOTHING_TO_CONFIRM);
});

it('potvrzení přijetí, o kterém řemeslník neví: odmítnuto, zákazníkovi nic', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    $model = templateTurn($company, $room, [templateCall(ReceiptConfirmationTemplate::NAME), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(ReceiptConfirmationOffer::TRADESMAN_UNAWARE)
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('tvrzení chybí nebo je dvakrát: odmítnuto, zákazníkovi nic', function (int $count) {
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));

    $model = templateTurn($scene->company, sceneRoom($scene), [templateCall(TomorrowConfirmTemplate::NAME, array_fill(0, $count, ['kind' => 'appointment', 'id' => $appointment])), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(SendCustomerTemplateTool::CLAIMS, TomorrowConfirmTemplate::NAME, 'appointment'))
        ->and(RecordingOutbound::$sent)->toBe([]);
})->with(['bez tvrzení' => 0, 'dvakrát' => 2]);

it('tah nad zakázkou s termínem jiné zakázky téhož zákazníka: odmítnuto', function () {
    $scene = Appointments::scene();
    $other = new Appointments($scene->company, $scene->workerId, $scene->customerId, Jobs::create($scene->company, $scene->customerId, 'Kuchyň Nováková'));
    $appointment = $other->agreed(Appointments::slot('2026-11-10 09:00'));
    BlindFake::knows($appointment, 'test chyby: termín jiné zakázky téhož zákazníka, který složka této zakázky nemá; fake ho posílá schválně');
    CompanyActions::run($scene->company, new RecordCue('job', $scene->jobId, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $model = FakeModel::swap([templateCall(TomorrowConfirmTemplate::NAME, [['kind' => 'appointment', 'id' => $appointment]]), ReplyTurns::silent()]);

    app(AssistantTurns::class)->run($scene->company->id, 'job', $scene->jobId, AssistantMode::Watcher);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(TomorrowConfirmOffer::NOT_AGREED, $appointment))
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('tah, který řemeslník zrušil během volání nástroje: předání ho zastaví a zákazníkovi nic (review #1261 L4)', function () {
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    $armed = false;
    $cancelled = false;
    // Zrušení až ve chvíli, kdy nabídka čte termín: smyčka tahu ho před voláním nástrojů nezachytí, zachytí ho až předání.
    Appointment::retrieved(function () use (&$armed, &$cancelled): void {
        if ($armed && ! $cancelled) {
            $cancelled = DB::connection(Connections::OWNER)->table('assistant_turns')->where('state', 'running')->update(['cancelled_at' => now()]) > 0;
        }
    });
    $call = function (Prompt $prompt) use ($appointment, &$armed): Reply {
        $armed = true;

        return templateCall(TomorrowConfirmTemplate::NAME, [['kind' => 'appointment', 'id' => $appointment]]);
    };

    templateTurn($scene->company, sceneRoom($scene), [$call, ReplyTurns::silent()]);

    expect($cancelled)->toBeTrue()
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($scene->company, sceneRoom($scene)))->toBe([]);
});

it('tah spadne po zařazení zprávy a obnoví se: zákazník dostane jednu zprávu a rozhodnutí je acted', function () {
    $scene = Appointments::scene();
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    $room = sceneRoom($scene);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => templateTurn($scene->company, $room, [templateCall(TomorrowConfirmTemplate::NAME, [['kind' => 'appointment', 'id' => $appointment]])]))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($scene->company, $room, AssistantMode::Watcher);

    expect(Turns::outbound($scene->company, $room))->toHaveCount(1)
        ->and(templateDecisions($scene->company)[0]->kind)->toBe(DecisionKind::Acted);
});

it('dvě volání v jedné odpovědi: druhé odmítne brána a zákazník dostane jednu zprávu', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    Proposals::question($company, $room);
    $call = fn (string $id) => new ToolCall($id, SendCustomerTemplateTool::NAME, json_encode(['template_id' => ReceiptConfirmationTemplate::NAME, 'claims' => []], JSON_THROW_ON_ERROR));

    templateTurn($company, $room, [new Reply([$call('call_a'), $call('call_b')], StopReason::ToolCall)]);

    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(Turns::steps($company))->toContain('gate_decision:reject');
});

it('volný text zákazníkovi bez template_id: brána ho odmítne, zákazník nic a v tahu je krok', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    $model = templateTurn($company, $room, [Reply::withToolCall(SendCustomerTemplateTool::NAME, ['text' => 'Dobrý den, opravu zvládneme ve čtvrtek.'], id: 'call_free'), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(ToolInputStep::INVALID_INPUT)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(Turns::steps($company))->toContain('gate_decision:reject')
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($company, $room))->toBe([]);
});

it('člověk v režimu „mluvím jen já“: šablona odmítnutá, otázka řemeslníkovi projde', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    Outbound::silent($company, (string) Outbound::roomPerson($company, $room));

    $model = templateTurn($company, $room, [
        templateCall(ReceiptConfirmationTemplate::NAME),
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník čeká na odpověď, ozveš se mu?'], id: 'call_ask'),
        Reply::withText('Zeptala jsem se.'),
    ]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(TemplateGuards::SILENT)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[1][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and(array_map(fn (Proposal $card) => $card->type, templateCards($company)))->toBe(['question'])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('šablona mimo katalog myšlení (slibující, předání) neodejde', function (string $template) {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);

    $model = templateTurn($company, $room, [templateCall($template), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(RecordingOutbound::$sent)->toBe([]);
})->with(['appointment_confirmed', 'handoff', 'principal_will_reply', 'reply_pending']);
