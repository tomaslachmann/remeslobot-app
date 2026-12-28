<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\WriteCustomer\CardNote\OwnTextCardNote;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\CustomerReply\ReplyRoute;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Route\MessageRoute;
use App\Domain\Rooms\Outbound\Stops\StoppedQueue;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Memo\ScopedMemo;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Rules;

/*
 * Dohoda „nikdy nezahajuj“ na rozsahu zakázky (#260 část b2, #137). Zakázku zprávy zná pojistka myšlení z ohniska tahu
 * a zařazení i převzetí ze zprávy (`room_messages.job_id`), i když zpráva odejde až schválením karty. Rozhodují proto stejně.
 * Zpráva o záznamu zakázky (termín, faktura, nabídka) ji nese odkudkoli: `JobAgreementAnyOriginTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákaz na zakázce, myšlení nad tou zakázkou chce šablonu / vlastní text | `agreement_forbids`, zákazníkovi nic |
 * | zákaz na zakázce, myšlení nad místností téhož zákazníka připomene její termín / termín jiné zakázky | neodejde / odejde se zakázkou termínu |
 * | zpráva s jinou zakázkou nebo bez zakázky zařazená před zákazem | odejde |
 * | myšlení nad zakázkou zprávu zařadí, pak zákaz na té zakázce | zpráva zakázku nese, převzetí ji stáhne `agreement_forbids` |
 * | karta z myšlení nad zakázkou schválená na ráno, v noci zákaz na té zakázce | ráno se stáhne `agreement_forbids` |
 * | karta z myšlení nad zakázkou, zákaz na té zakázce ještě před schválením | schválení nic nezařadí |
 * | čekající karta z myšlení nad zakázkou, zákaz na té zakázce | karta už neukáže, kudy zpráva půjde |
 * | zákaz na člověku, povolení na zakázce (`forbids: false`), šablona z myšlení nad ní | odejde i při převzetí, i schválená z karty |
 * | totéž, vlastní text z myšlení nad ní | sám neodejde: karta s důvodem a zakázkou, po schválení odejde (zakázku dává ohnisko tahu, ne záznam) |
 * | zákaz na jiné zakázce zákazníka, vlastní text z myšlení nad zakázkou | karta, která řekne zakázku dohody i zakázku zprávy |
 * | totéž, ale vlastní text bez záznamu z myšlení nad jinou zakázkou / nad místností | drží zákaz člověka |
 * | zákaz na člověku a povolení na zakázce, zpráva jde kontaktní osobě, která má vlastní zákaz | drží zákaz kontaktní osoby |
 * | karta s vlastním textem z myšlení nad místností | po schválení odejde bez zakázky |
 * | další myšlení nad zakázkou, která zprávu nese | složka zakázky ukáže zprávu (`this`) i odpověď zákazníka |
 * | zakázka přejde na jiného zákazníka (po zařazení i před schválením karty), zákaz na ní zadaný před převodem i po něm | zákaz drží dál, výsledek úkonu zprávu jmenuje |
 * | totéž bez dohod | zpráva odejde a zakázku nese |
 * | zakázka přejde na jiného zákazníka po zařazení, povolení na ní, zákaz na původním | nezařadí se / převzetí ji stáhne, cizí povolení ji nepustí |
 * | zákaz na zakázce o penězích, zákaz na člověku bez tématu, připomínka termínu z myšlení nad zakázkou | zastaví zákaz člověka |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00 (myšlení), úterý 3. 11. 2026 10:00 (odchozí zprávy).
 */

uses(CleanDatabase::class);

const JOB_SCOPE_TEXT = 'Dobrý den, prosím o fotky podlahy, ať víme, co s sebou.';

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    RecordingOutbound::reset();
    GrantedAreas::install(granted: true, onlyType: AppointmentsArea::class, messages: false);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('zákaz na zakázce: myšlení nad tou zakázkou zprávu nezahájí', function (string $tool, array $input) {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    $ban = 'Sama nezahajuj zprávy.';
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => true]);
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    $input = $tool === SendCustomerTemplateTool::NAME ? [...$input, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]] : $input;

    $model = WatcherThoughts::job($scene, [Reply::withToolCall($tool, $input, id: 'call_customer'), ReplyTurns::silent('agreement_forbids')]);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(TemplateGuards::AGREEMENT, $ban), true])
        ->and(RecordingOutbound::$sent)->toBe([]);
})->with([
    'šablona' => [SendCustomerTemplateTool::NAME, ['template_id' => TomorrowConfirmTemplate::NAME]],
    'vlastní text' => [WriteCustomerTool::NAME, ['text' => 'Dobrý den, zítra v 9 přijdeme.', 'topic' => 'appointments']],
]);

it('zákaz na zakázce drží i zprávu o jejím termínu z myšlení nad místností; o termínu jiné zakázky zpráva odejde', function (bool $banned) {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    Rules::agree($scene->company, 'never_initiate', 'job', $banned ? $scene->jobId : Jobs::create($scene->company, $scene->customerId), Rules::COMPOSED, ['forbids' => true]);
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));

    WatcherThoughts::cue($scene);
    $model = WatcherThoughts::think($scene, Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => TomorrowConfirmTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_tomorrow'));

    expect(array_map(fn (array $sent) => [RecordingOutbound::template($sent['message']), $sent['message']->jobId], RecordingOutbound::$sent))->toBe($banned ? [] : [[TomorrowConfirmTemplate::NAME, $scene->jobId]])
        ->and(array_column(ReplyTurns::results($model), 1))->toBe($banned ? [true] : []);
})->with(['zákaz na zakázce termínu' => true, 'zákaz na jiné zakázce' => false]);

it('zpráva zařazená před zákazem na zakázce: převzetí ji podle její zakázky stáhne, nebo pustí', function (string $carries, string $outcome) {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at('2026-11-03 10:00');
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $banned = Jobs::create($a, $customer['person']);
    $other = Jobs::create($a, $customer['person']);
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']));
    $jobId = ['zakázka se zákazem' => $banned, 'jiná zakázka' => $other, 'bez zakázky' => null][$carries];
    // Zakázku zprávě nastaví test: tady jde jen o to, co s ní udělá převzetí.
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['job_id' => $jobId]);
    Rules::agree($a, 'never_initiate', 'job', $banned, Rules::COMPOSED, ['forbids' => true]);

    Outbound::at('2026-11-03 10:02');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));

    expect($claim->data['outcome'] ?? null)->toBe($outcome)
        ->and($claim->data['reason'] ?? null)->toBe($outcome === 'withdrawn' ? ClaimMessage::AGREEMENT_FORBIDS : null);
})->with([
    'se zakázkou se zákazem' => ['zakázka se zákazem', 'withdrawn'],
    's jinou zakázkou' => ['jiná zakázka', 'dispatching'],
    'zpráva bez zakázky: zákaz na zakázce ji nedrží' => ['bez zakázky', 'dispatching'],
]);

/** Myšlení nad zakázkou scény pošle zákazníkovi `$tool`: šablonu k termínu `$appointment`, nebo vlastní text; tah pokračuje `$after`. Vrátí model. */
function jobScopeThought(Appointments $scene, string $tool, string $appointment, ?Reply $after = null): FakeModel
{
    $input = $tool === WriteCustomerTool::NAME
        ? ['text' => JOB_SCOPE_TEXT, 'topic' => 'appointments']
        : ['template_id' => TomorrowConfirmTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]];

    return WatcherThoughts::job($scene, [Reply::withToolCall($tool, $input, id: 'call_customer'), ...($tool === WriteCustomerTool::NAME ? [ReplyTurns::checkPasses()] : []), $after ?? ReplyTurns::silent()]);
}

/** Skutečná fronta místo záznamu a scéna s termínem na zítřek; vrátí scénu a termín. @return array{Appointments, string} */
function jobScopeQueue(string $at): array
{
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at($at);
    $scene = Appointments::scene();

    return [$scene, $scene->agreed(Appointments::slot('2026-11-10 09:00'))];
}

/** Zprávy, které myšlení nebo schválená karta zákazníkovi scény zařadily. @return list<RoomMessage> */
function jobScopeMessages(Appointments $scene): array
{
    return array_values(array_filter(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)), fn (RoomMessage $message) => $message->held_as_assistant));
}

/** Řemeslník schválí jedinou kartu z myšlení. */
function jobScopeApprove(Appointments $scene, bool $morning = false): Proposal
{
    $cards = array_values(array_filter(Outbound::proposals($scene->company), fn (Proposal $card) => $card->type === 'approval'));
    expect($cards)->toHaveCount(1);
    Proposals::answer($scene->company, Proposals::tradesman($scene->company), $cards[0]->id, ['decision' => 'approve', ...($morning ? ['morning' => true] : [])]);
    Turns::drainEvents();

    return Proposals::load($scene->company, $cards[0]->id);
}

it('zprávu z myšlení nad zakázkou zařazenou před zákazem na té zakázce převzetí stáhne', function () {
    [$scene, $appointment] = jobScopeQueue('2026-11-09 10:00');

    jobScopeThought($scene, SendCustomerTemplateTool::NAME, $appointment);
    [$message] = jobScopeMessages($scene);
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => true]);
    Outbound::at('2026-11-09 10:10');
    $claim = app(Actions::class)->run(Actor::system($scene->company->id), new ClaimMessage($message->id));

    expect($message->job_id)->toBe($scene->jobId)
        ->and($claim->data['outcome'] ?? null)->toBe('withdrawn')
        ->and($claim->data['reason'] ?? null)->toBe(ClaimMessage::AGREEMENT_FORBIDS);
});

it('karta z myšlení nad zakázkou schválená na ráno a v noci zákaz na té zakázce: ráno se stáhne', function (string $tool) {
    GrantedAreas::install(messages: false);
    [$scene, $appointment] = jobScopeQueue('2026-11-08 21:00');
    $appointment = $tool === WriteCustomerTool::NAME ? $appointment : $scene->agreed(Appointments::slot('2026-11-09 15:00'));
    jobScopeThought($scene, $tool, $appointment);

    jobScopeApprove($scene, morning: true);
    [$message] = jobScopeMessages($scene);
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => true]);
    Outbound::dispatch('2026-11-09 09:00');

    expect($message->job_id)->toBe($scene->jobId)
        ->and(Outbound::message($scene->company, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::AGREEMENT_FORBIDS);
})->with([SendCustomerTemplateTool::NAME, WriteCustomerTool::NAME]);

it('karta z myšlení nad zakázkou a zákaz na té zakázce před schválením: schválení nic nezařadí', function (string $tool) {
    GrantedAreas::install(messages: false);
    [$scene, $appointment] = jobScopeQueue('2026-11-09 10:00');
    jobScopeThought($scene, $tool, $appointment);
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => true]);

    $card = jobScopeApprove($scene);

    expect(jobScopeMessages($scene))->toBe([])
        ->and($card->outcome)->toBe(SettlementOutcome::Failed);
})->with([SendCustomerTemplateTool::NAME, WriteCustomerTool::NAME]);

it('čekající karta z myšlení nad zakázkou ukáže, kudy zpráva půjde, a po zákazu na té zakázce už žádnou cestu', function () {
    GrantedAreas::install(messages: false);
    [$scene, $appointment] = jobScopeQueue('2026-11-09 10:00');
    jobScopeThought($scene, SendCustomerTemplateTool::NAME, $appointment);
    $route = function () use ($scene): ?MessageRoute {
        $card = array_find(Outbound::proposals($scene->company), fn (Proposal $card) => $card->type === 'approval');

        return CompanyContext::run($scene->company->id, fn () => app(CustomerReplyCommand::class)->route($card->payload['command']['input'], $card));
    };

    $before = $route();
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => true]);

    expect($before)->not->toBeNull()
        ->and($route())->toBeNull();
});

it('zákaz na člověku a povolení na zakázce: šablona z myšlení nad ní odejde, pojistka, zařazení i převzetí rozhodnou stejně', function (bool $card) {
    GrantedAreas::install(granted: ! $card, messages: ! $card);
    [$scene, $appointment] = jobScopeQueue('2026-11-09 10:00');
    Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => false]);

    jobScopeThought($scene, SendCustomerTemplateTool::NAME, $appointment);
    if ($card) {
        jobScopeApprove($scene);
    }
    Outbound::dispatch('2026-11-09 10:10');

    expect(array_map(fn (RoomMessage $message) => [$message->job_id, $message->status], jobScopeMessages($scene)))->toBe([[$scene->jobId, OutboundStatus::Sent]]);
})->with(['bez karty' => false, 'schválená karta' => true]);

// Review S3 (zakladatel 28. 12. 2026: „Karta a říct, žr se to bije a nabidnout reseni“): zakázku vlastního textu dává
// ohnisko tahu, ne záznam, o kterém text je. Když jsou s ní dohody mírnější než bez ní, potvrdí ji řemeslník na kartě.
it('zákaz na člověku a povolení na zakázce: vlastní text z myšlení nad ní sám neodejde, jde na kartu s důvodem a zakázkou a odejde po schválení', function (bool $granted) {
    GrantedAreas::install(granted: $granted, messages: $granted);
    [$scene, $appointment] = jobScopeQueue('2026-11-09 10:00');
    Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => false]);

    jobScopeThought($scene, WriteCustomerTool::NAME, $appointment);
    Outbound::dispatch('2026-11-09 10:05');
    $before = jobScopeMessages($scene);
    $card = jobScopeApprove($scene);
    Outbound::dispatch('2026-11-09 10:10');

    expect($before)->toBe([])
        ->and($card->payload['text'])->toEndWith('Můžu to poslat?'.sprintf(OwnTextCardNote::ASKED, '„Sama nezahajuj zprávy.“').sprintf(OwnTextCardNote::JOB, Jobs::load($scene->company, $scene->jobId)->title))
        ->and(array_map(fn (RoomMessage $message) => [$message->job_id, $message->status], jobScopeMessages($scene)))->toBe([[$scene->jobId, OutboundStatus::Sent]]);
})->with(['port brány zprávy pouští' => true, 'port brány se ptá' => false]);

// Totéž obráceně: zákaz jiné zakázky téhož zákazníka text z myšlení nad touhle sám nepustí; karta řekne obě zakázky
// (zakladatel 27. 12. 2026: „Říct obě zakázky (Recommended)“).
it('zákaz na jiné zakázce zákazníka: vlastní text z myšlení nad zakázkou jde na kartu, která řekne obě zakázky', function () {
    GrantedAreas::install();
    [$scene, $appointment] = jobScopeQueue('2026-11-09 10:00');
    $bathroom = Jobs::create($scene->company, $scene->customerId, 'Koupelna');
    Rules::agree($scene->company, 'never_initiate', 'job', $bathroom, Rules::COMPOSED, ['forbids' => true]);

    jobScopeThought($scene, WriteCustomerTool::NAME, $appointment);
    $card = jobScopeApprove($scene);

    expect($card->payload['text'])->toEndWith('Můžu to poslat?'.sprintf(OwnTextCardNote::ELSEWHERE, 'Koupelna', '„Sama nezahajuj zprávy.“').sprintf(OwnTextCardNote::ABOUT, Jobs::load($scene->company, $scene->jobId)->title))
        ->and(array_map(fn (RoomMessage $message) => $message->job_id, jobScopeMessages($scene)))->toBe([$scene->jobId]);
});

it('povolení na zakázce nepustí vlastní text z myšlení nad jinou zakázkou ani nad místností téhož zákazníka', function (bool $otherJob) {
    [$scene] = jobScopeQueue('2026-11-09 10:00');
    Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => false]);
    $write = Reply::withToolCall(WriteCustomerTool::NAME, ['text' => JOB_SCOPE_TEXT, 'topic' => 'appointments'], id: 'call_customer');

    if ($otherJob) {
        $model = WatcherThoughts::job($scene, [$write, ReplyTurns::silent('agreement_forbids')], Jobs::create($scene->company, $scene->customerId));
    } else {
        WatcherThoughts::cue($scene);
        $model = WatcherThoughts::think($scene, $write);
    }

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(TemplateGuards::AGREEMENT, 'Sama nezahajuj zprávy.'), true])
        ->and(jobScopeMessages($scene))->toBe([]);
})->with(['jiná zakázka' => true, 'místnost' => false]);

it('zákaz na zakázce jen o penězích: připomínku termínu z myšlení nad ní zastaví zákaz člověka', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);

    $model = jobScopeThought($scene, SendCustomerTemplateTool::NAME, $scene->agreed(Appointments::slot('2026-11-10 09:00')), after: ReplyTurns::silent('agreement_forbids'));

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(TemplateGuards::AGREEMENT, 'Sama nezahajuj zprávy.'), true])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('povolení na zakázce platí pro zákazníka místnosti, ne pro kontaktní osobu s vlastním zákazem, které zpráva jde', function (bool $contactBanned) {
    [$scene] = jobScopeQueue('2026-11-09 10:00');
    $contact = People::create($scene->company, 'Jana Nováková', '+420602111222', roles: []);
    expect(Jobs::run($scene->company, new AddJobContact($scene->jobId, $contact))->ok())->toBeTrue();
    $received = Rooms::sms($scene->company, '+420602111222', 'Kdy přijedete?');
    Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => false]);
    if ($contactBanned) {
        Rules::agree($scene->company, 'never_initiate', 'person', $contact, Rules::COMPOSED, ['forbids' => true]);
    }

    $stop = CompanyContext::run($scene->company->id, fn () => CustomerStop::queued($received->roomId, app(MessageOrigins::class)->of(InitiatedBy::Assistant), true, false, null, 'appointments', $received->messageId, $scene->jobId));

    expect($received->roomId)->toBe(WatcherThoughts::room($scene))
        ->and($stop?->personId)->toBe($contactBanned ? $contact : null);
})->with(['kontaktní osoba má zákaz' => true, 'kontaktní osoba zákaz nemá' => false]);

it('karta s vlastním textem z myšlení nad místností zakázku nenese', function () {
    GrantedAreas::install(messages: false);
    [$scene] = jobScopeQueue('2026-11-09 10:00');
    WatcherThoughts::cue($scene);
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, ReplyTurns::checkPasses());
    WatcherThoughts::think($scene, Reply::withToolCall(WriteCustomerTool::NAME, ['text' => JOB_SCOPE_TEXT, 'topic' => 'appointments'], id: 'call_customer'));

    jobScopeApprove($scene);

    expect(array_map(fn (RoomMessage $message) => $message->job_id, jobScopeMessages($scene)))->toBe([null]);
});

it('zakázku karty určuje tah, který ji založil: myslící nad zakázkou tu svou, i ve výpisu víc karet, jiný tah žádnou', function () {
    $scene = Appointments::scene();
    $other = Jobs::create($scene->company, $scene->customerId);
    $turn = fn (AssistantMode $mode, string $job) => Turns::finished($scene->company, $mode, $job, 'job', $mode === AssistantMode::Watcher ? CueStart::TRIGGER : 'message');
    $turns = [$turn(AssistantMode::Watcher, $scene->jobId), $turn(AssistantMode::Watcher, $other), $turn(AssistantMode::Customer, $scene->jobId), null];
    $reply = CustomerReplyCommand::call(InitiatedBy::Assistant, ['text' => JOB_SCOPE_TEXT], null, OwnTextReply::NAME)->input;

    $jobs = CompanyContext::run($scene->company->id, fn () => ScopedMemo::run(fn () => array_map(fn (?string $turn) => app(ReplyRoute::class)->jobId($reply, $turn), $turns)));

    expect($jobs)->toBe([$scene->jobId, $other, null, null]);
});

it('zpráva z myšlení nad zakázkou: složka zakázky i místnosti ukáže i odpověď zákazníka', function (string $tool, bool $card) {
    GrantedAreas::install(granted: ! $card, messages: ! $card);
    [$scene, $appointment] = jobScopeQueue('2026-11-09 10:00');
    jobScopeThought($scene, $tool, $appointment);
    if ($card) {
        jobScopeApprove($scene);
    }
    Outbound::dispatch('2026-11-09 10:10');
    Rooms::sms($scene->company, '777123456', 'Ano, zítra v devět platí.');
    $room = WatcherThoughts::room($scene);
    $sent = jobScopeMessages($scene);

    expect(array_column($sent, 'job_id'))->toBe([$scene->jobId])
        ->and(array_slice(array_map(fn (array $message) => [$message['body'], $message['about_job']], Dossiers::of($scene->company, 'job', $scene->jobId)['recent_messages']), -2))
        ->toBe([[$sent[0]->body, 'this'], ['Ano, zítra v devět platí.', 'not_determined']])
        ->and(array_slice(array_column(Dossiers::of($scene->company, 'room', $room)['recent_messages'], 'body'), -2))->toBe([$sent[0]->body, 'Ano, zítra v devět platí.']);
})->with([SendCustomerTemplateTool::NAME, WriteCustomerTool::NAME])->with(['bez karty' => false, 'schválená karta' => true]);

/** Myšlení nad zakázkou bez termínu pošle vlastní text; vrátí tu zakázku (termín by změnu zákazníka nepustil). */
function jobScopeMovable(Appointments $scene, ?Closure $before = null): string
{
    $job = Jobs::create($scene->company, $scene->customerId);
    $before?->__invoke($job);
    WatcherThoughts::job($scene, [Reply::withToolCall(WriteCustomerTool::NAME, ['text' => JOB_SCOPE_TEXT, 'topic' => 'appointments'], id: 'call_customer'), ReplyTurns::checkPasses(), ReplyTurns::silent()], $job);

    return $job;
}

function jobScopeMoveJob(Appointments $scene, string $job): void
{
    $other = People::create($scene->company, 'Karel Dvořák', '+420602333444');
    expect(Jobs::run($scene->company, new ChangeJobCustomer($job, $other, Jobs::load($scene->company, $job)->version))->ok())->toBeTrue();
}

it('zakázka přešla na jiného zákazníka před schválením karty: zpráva původního ji nese dál a rozhodnou zákazy obou', function (?bool $jobForbids, bool $customerForbids, bool $queued) {
    GrantedAreas::install(messages: false);
    [$scene] = jobScopeQueue('2026-11-09 10:00');
    $job = jobScopeMovable($scene);
    jobScopeMoveJob($scene, $job);
    if ($jobForbids !== null) {
        Rules::agree($scene->company, 'never_initiate', 'job', $job, Rules::COMPOSED, ['forbids' => $jobForbids]);
    }
    if ($customerForbids) {
        Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true]);
    }

    jobScopeApprove($scene);

    expect(array_map(fn (RoomMessage $message) => $message->job_id, jobScopeMessages($scene)))->toBe($queued ? [$job] : []);
})->with([
    'bez dohod' => [null, false, true],
    'zákaz na zakázce, která už je jiného' => [true, false, false],
    'povolení na ní nepřebije zákaz původního zákazníka' => [false, true, false],
]);

it('zákaz na zakázce drží zprávu o ní i po převodu na jiného zákazníka a řemeslník se to dozví', function (bool $banFirst, bool $card) {
    $card ? GrantedAreas::install(messages: false) : GrantedAreas::install();
    [$scene] = jobScopeQueue('2026-11-09 10:00');
    $job = jobScopeMovable($scene);
    if ($card) {
        jobScopeApprove($scene);
    }
    $steps = [
        fn () => Rules::agree($scene->company, 'never_initiate', 'job', $job, Rules::COMPOSED, ['forbids' => true]),
        fn () => jobScopeMoveJob($scene, $job),
    ];
    foreach ($banFirst ? $steps : array_reverse($steps) as $step) {
        $step();
    }
    $note = CompanyContext::run($scene->company->id, fn () => app(StoppedQueue::class)->note());

    Outbound::dispatch('2026-11-09 10:10');

    expect(jobScopeMessages($scene)[0])->job_id->toBe($job)->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and($note)->toContain('prosím o fotky podlahy');
})->with(['zákaz před převodem' => true, 'zákaz po převodu' => false])->with(['bez karty' => false, 'schválená karta' => true]);

it('zakázka přešla na jiného zákazníka po zařazení: povolení na ní zprávu původního při převzetí nepustí', function (bool $moved, OutboundStatus $status) {
    GrantedAreas::install();
    [$scene] = jobScopeQueue('2026-11-09 10:00');
    $job = jobScopeMovable($scene, function (string $job) use ($scene): void {
        Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true]);
        Rules::agree($scene->company, 'never_initiate', 'job', $job, Rules::COMPOSED, ['forbids' => false]);
    });
    // Zakázku dalo ohnisko tahu a povolení na ní je mírnější než zákaz člověka: řemeslník ji potvrdil na kartě.
    jobScopeApprove($scene);
    expect(array_map(fn (RoomMessage $message) => $message->job_id, jobScopeMessages($scene)))->toBe([$job]);
    if ($moved) {
        jobScopeMoveJob($scene, $job);
    }

    Outbound::dispatch('2026-11-09 10:10');

    expect(jobScopeMessages($scene)[0]->status)->toBe($status);
})->with(['přešla' => [true, OutboundStatus::Withdrawn], 'nepřešla' => [false, OutboundStatus::Sent]]);

// Review S6: scénář 14 z myšlení. Zpráva z myšlení nad místností zakázku nenese, zákaz je jen na jedné ze zakázek.
it('scénář 14 z myšlení: vlastní text nad místností zákaz na jedné z otevřených zakázek zastaví otázkou na zakázku', function () {
    [$scene] = jobScopeQueue('2026-11-09 10:00');
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => true]);
    WatcherThoughts::cue($scene);

    $model = WatcherThoughts::think($scene, Reply::withToolCall(WriteCustomerTool::NAME, ['text' => JOB_SCOPE_TEXT, 'topic' => 'appointments'], id: 'call_customer'));

    expect(ReplyTurns::results($model)[0][0])->toStartWith(explode('%1$s', TemplateGuards::WHICH_JOB)[0].'Sama nezahajuj zprávy.')
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(jobScopeMessages($scene))->toBe([]);
});

// Review S6: karta z myšlení říká, kvůli které dohodě se Bára ptá (ADR 0051, scénář 15).
it('scénář 15 z myšlení: „zeptej se“ na jedné z otevřených zakázek dá vlastní text nad místností na kartu s důvodem', function () {
    [$scene] = jobScopeQueue('2026-11-09 10:00');
    Rules::agree($scene->company, 'autonomy', 'job', $scene->jobId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']);
    WatcherThoughts::cue($scene);
    FakeModel::swap([Reply::withToolCall(WriteCustomerTool::NAME, ['text' => JOB_SCOPE_TEXT, 'topic' => 'appointments'], id: 'call_customer'), ReplyTurns::checkPasses(), ReplyTurns::silent()]);

    Turns::run($scene->company, WatcherThoughts::room($scene), AssistantMode::Watcher);

    $cards = array_values(array_filter(Outbound::proposals($scene->company), fn (Proposal $card) => $card->type === 'approval'));
    expect(jobScopeMessages($scene))->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->payload['text'])->toEndWith(sprintf(OwnTextCardNote::ASKED, '„Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv se nejdřív zeptej.“'));
});

// Review B2: fronta skládá ze zprávy týž úkon jako nástroj (`InitiatedActs`), takže vlastní text bez zakázky zastaví
// i zákaz, který po zařazení přibyl na některé otevřené zakázce zákazníka; výčet zastavených zpráv ho jmenuje taky.
it('vlastní text bez zakázky zařazený před zákazem na jedné z otevřených zakázek převzetí stáhne', function () {
    GrantedAreas::install();
    [$scene] = jobScopeQueue('2026-11-09 10:00');
    WatcherThoughts::cue($scene);
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, ReplyTurns::checkPasses());
    WatcherThoughts::think($scene, Reply::withToolCall(WriteCustomerTool::NAME, ['text' => JOB_SCOPE_TEXT, 'topic' => 'appointments'], id: 'call_customer'));
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => true]);
    $note = CompanyContext::run($scene->company->id, fn () => app(StoppedQueue::class)->note());

    Outbound::dispatch('2026-11-09 10:10');

    expect(jobScopeMessages($scene)[0])->job_id->toBeNull()->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and($note)->toContain('prosím o fotky podlahy');
});
