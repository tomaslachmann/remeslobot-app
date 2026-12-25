<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Rules;

/*
 * Dohoda „nikdy nezahajuj“ na rozsahu zakázky (#260 část b2, orchestrátor 23. 11. 2026: cesta (a)+(b)+(c)). Zakázku
 * zprávy zná pojistka myšlení z ohniska tahu (`job_id`) a převzetí ze zprávy (`room_messages.job_id`). Zařazení ji
 * nezná: zpráva z myšlení `job_id` nenese (TODO(#137)), takže zákaz na zakázce uzavřený až po zařazení ji nezastaví.
 * Převzetí se zakázkou test ověří na zprávě, které `job_id` nastaví sám.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákaz na zakázce, myšlení nad tou zakázkou chce šablonu / vlastní text | `agreement_forbids`, zákazníkovi nic |
 * | zákaz na zakázce, myšlení nad místností téhož zákazníka připomene termín | zpráva odejde (zákaz drží jen zprávy té zakázky) |
 * | zpráva se zakázkou (`job_id` nastaví test) zařazená před zákazem na té zakázce | při převzetí stažená `agreement_forbids` |
 * | zpráva s jinou zakázkou zařazená před zákazem | odejde |
 * | zpráva bez zakázky, zákaz na zakázce | odejde (zákaz na zakázce ji nedrží) |
 * | myšlení nad zakázkou zprávu zařadí bez `job_id` (do #137), pak zákaz na té zakázce | převzetí ji pustí (mezera do #137) |
 * | zákaz na člověku, povolení na zakázce (`forbids: false`), myšlení nad zakázkou | zastaví zákaz člověka (do #137, review #1426 S1) |
 * | zákaz na zakázce o penězích, zákaz na člověku bez tématu, připomínka termínu z myšlení nad zakázkou | zastaví zákaz člověka |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00 (myšlení), úterý 3. 11. 2026 10:00 (odchozí zprávy).
 */

uses(CleanDatabase::class);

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

it('zákaz na zakázce nedrží myšlení nad místností téhož zákazníka', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => true]);
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));

    WatcherThoughts::cue($scene);
    WatcherThoughts::think($scene, Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => TomorrowConfirmTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_tomorrow'));

    expect(array_map(fn (array $sent) => RecordingOutbound::template($sent['message']), RecordingOutbound::$sent))->toBe([TomorrowConfirmTemplate::NAME]);
});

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
    // Zařazení `job_id` neukládá (TODO(#137)); test ho zprávě nastaví, jak ho ponese zpráva z myšlení nad zakázkou.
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

it('mezera do #137: zprávu z myšlení nad zakázkou zařazenou před zákazem na té zakázce převzetí pustí', function () {
    Outbound::at('2026-11-09 10:00');
    $scene = Appointments::scene();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));

    WatcherThoughts::job($scene, [Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => TomorrowConfirmTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_tomorrow'), ReplyTurns::silent()]);
    $message = DB::connection(Connections::OWNER)->table('room_messages')->where('company_id', $scene->company->id)->where('template', TomorrowConfirmTemplate::NAME)->sole();
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, ['forbids' => true]);
    Outbound::at('2026-11-09 10:10');
    $claim = app(Actions::class)->run(Actor::system($scene->company->id), new ClaimMessage($message->id));

    // TODO(#137): zpráva z myšlení ponese zakázku, převzetí ji pak stáhne (`withdrawn`) a tenhle test se vědomě otočí.
    expect($message->job_id)->toBeNull()
        ->and($claim->data['outcome'] ?? null)->toBe('dispatching');
});

it('souběh rozsahů: myšlení nad zakázkou zastaví zákaz člověka, když ho dohoda na zakázce nepřebije', function (array $jobParams) {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    $personBan = 'Sama nezahajuj zprávy.';
    Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($scene->company, 'never_initiate', 'job', $scene->jobId, Rules::COMPOSED, $jobParams);
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));

    $model = WatcherThoughts::job($scene, [Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => TomorrowConfirmTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_tomorrow'), ReplyTurns::silent('agreement_forbids')]);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(TemplateGuards::AGREEMENT, $personBan), true])
        ->and(RecordingOutbound::$sent)->toBe([]);
})->with([
    'zákaz na zakázce jen o penězích' => [['forbids' => true, 'topic' => 'money']],
    'povolení na zakázce (do #137 zákaz člověka neruší)' => [['forbids' => false]],
]);
