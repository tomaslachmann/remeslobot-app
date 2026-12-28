<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Proposals\Proposal;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpTemplate;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\Undelivered;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceReminders;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rules;

/*
 * Dohoda „nikdy nezahajuj“ na zakázce drží (nebo povoluje) zprávu o té zakázce, i když nevznikla z myšlení nad ní (#137).
 * Zakázku dává záznam, o kterém zpráva je; z textu se nepozná. Myšlení nad zakázkou samotnou je v `NeverInitiateJobScopeTest`.
 *
 * Myšlení nad místností zákazníka, zpráva nese záznam zakázky A (termín, faktura, nabídka, znovu poslaná zpráva o A):
 *
 * | Dohoda | Zpráva |
 * |---|---|
 * | žádná / zákaz na jiné zakázce | odejde a nese A |
 * | zákaz na A | neodejde |
 * | zákaz na člověku / i s povolením na jiné zakázce | neodejde |
 * | zákaz na člověku a povolení na A | odejde a nese A |
 *
 * Totéž platí, když dohoda přijde až mezi kartou a schválením nebo mezi zařazením a převzetím.
 *
 * Myšlení nad zakázkou B a záznam zakázky A: fakturu nabídka odmítne (jako termín a nabídku); znovu poslanou zprávu o A drží
 * zákaz na A i na B. Zpráva bez záznamu (vlastní text) zakázku nemá: `NeverInitiateJobScopeTest`.
 *
 * Rozhovor s řemeslníkem, výslovný pokyn a zákaz na zakázce: nic neodejde a Bára mu řekne proč, stejně jako u zákazu na
 * člověku (`RemindInvoiceToolTest`, `AppointmentCustomerBansTest`, `SendPaperTest`). Zprávy od kódu: `ReturnedRescheduleTest`,
 * `HandoverProtocolMessageTest`, `InvoiceByAgreementTest`, `AgreedTimeChangeTest`.
 */

uses(CleanDatabase::class);

/**
 * Dohody před zprávou o zakázce A zákazníka `$person`: [rozsah, forbids], a jestli zpráva odejde.
 */
dataset('job agreements', [
    'bez dohod' => [[], true],
    'zákaz na A' => [[['job', true]], false],
    'zákaz na jiné zakázce' => [[['other', true]], true],
    'zákaz na člověku' => [[['person', true]], false],
    'zákaz na člověku, povolení na A' => [[['person', true], ['job', false]], true],
    'zákaz na člověku, povolení na jiné zakázce' => [[['person', true], ['other', false]], false],
]);

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
});

/** Skutečná fronta místo záznamu; čas je `$at`. Scéna nabídky si ji zakládá sama. */
function anyOriginQueue(string $at): void
{
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at($at);
}

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** @param list<array{string, bool}> $agreements */
function anyOriginAgree(Company $company, string $person, string $job, string $other, array $agreements): void
{
    foreach ($agreements as [$scope, $forbids]) {
        $id = ['person' => $person, 'job' => $job, 'other' => $other][$scope];
        Rules::id(Rules::agree($company, 'never_initiate', $scope === 'person' ? 'person' : 'job', $id, Rules::COMPOSED, ['forbids' => $forbids]));
    }
}

/** Tah Hlídače nad `$type` `$id` s odpověďmi modelu `$replies`. @param list<Reply> $replies */
function anyOriginWatch(Company $company, string $type, string $id, array $replies): void
{
    CompanyActions::run($company, new RecordCue($type, $id, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    FakeModel::swap($replies);
    app(AssistantTurns::class)->run($company->id, $type, $id, AssistantMode::Watcher);
}

/** Myšlení nad místností `$room` pošle šablonu `$template` k záznamu `$id`. */
function anyOriginThinks(Company $company, string $room, string $template, string $kind, string $id): void
{
    BlindFake::knows($id, 'záznam z přípravy testu; čtení, ze kterého by ho Bára měla, test vynechává');
    anyOriginWatch($company, 'room', $room, [Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => $template, 'claims' => [['kind' => $kind, 'id' => $id]]], id: 'call_template'), ReplyTurns::silent()]);
}

/** Zakázky zpráv šablony `$template` v místnosti, které odešly. @return list<string|null> */
function anyOriginSent(Company $company, string $room, ?string $template): array
{
    return array_values(array_map(fn (RoomMessage $message) => $message->job_id, array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message) => $message->template === $template && $message->status === OutboundStatus::Sent)));
}

it('termín z myšlení nad místností: dohoda na jeho zakázce rozhodne v pojistce, na kartě i při převzetí stejně', function (string $when, array $agreements, bool $goes) {
    GrantedAreas::install(granted: $when !== 'mezi kartou a schválením', messages: false);
    anyOriginQueue('2026-11-09 10:00');
    $scene = Appointments::scene();
    $other = Jobs::create($scene->company, $scene->customerId);
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    $room = WatcherThoughts::room($scene);
    $agree = fn () => anyOriginAgree($scene->company, $scene->customerId, $scene->jobId, $other, $agreements);

    $when === 'před myšlením' ? $agree() : null;
    anyOriginThinks($scene->company, $room, TomorrowConfirmTemplate::NAME, 'appointment', $appointment);
    $when === 'před myšlením' ? null : $agree();
    if ($when === 'mezi kartou a schválením') {
        $cards = array_values(array_filter(Outbound::proposals($scene->company), fn (Proposal $card) => $card->type === 'approval'));
        expect($cards)->toHaveCount(1);
        Proposals::answer($scene->company, Proposals::tradesman($scene->company), $cards[0]->id, ['decision' => 'approve']);
        Turns::drainEvents();
    }
    Outbound::dispatch('2026-11-09 10:10');

    expect(anyOriginSent($scene->company, $room, TomorrowConfirmTemplate::NAME))->toBe($goes ? [$scene->jobId] : []);
})->with(['před myšlením', 'mezi kartou a schválením', 'mezi zařazením a převzetím'])->with('job agreements');

it('faktura z myšlení nad místností: rozhodne dohoda na její zakázce', function (array $agreements, bool $goes) {
    GrantedAreas::install(granted: true);
    anyOriginQueue('2026-11-05 10:00');
    $company = Companies::create('Hájek podlahy');
    Issuing::bankAccount($company);
    $job = DocumentDrafts::job($company);
    $invoice = InvoiceReminders::issued($company, $job);
    $room = CreditNotes::room($company, $invoice);
    $person = (string) Jobs::load($company, $job)->customer_person_id;
    anyOriginAgree($company, $person, $job, Jobs::create($company, $person), $agreements);
    Outbound::at('2026-11-23 09:00');

    anyOriginThinks($company, $room, InvoiceReminderTemplate::NAME, 'invoice', $invoice);
    Outbound::dispatch('2026-11-23 09:05');

    expect(anyOriginSent($company, $room, InvoiceReminderTemplate::NAME))->toBe($goes ? [$job] : []);
})->with('job agreements');

it('faktura jiné zakázky z myšlení nad zakázkou: nabídka ji odmítne, i když ji dohody nedrží', function () {
    GrantedAreas::install(granted: true);
    anyOriginQueue('2026-11-05 10:00');
    $company = Companies::create('Hájek podlahy');
    Issuing::bankAccount($company);
    $job = DocumentDrafts::job($company);
    $invoice = InvoiceReminders::issued($company, $job);
    $other = Jobs::create($company, (string) Jobs::load($company, $job)->customer_person_id);
    BlindFake::knows($invoice, 'faktura jiné zakázky; složka ji neukazuje, test hlídá, že ji nabídka odmítne');
    Outbound::at('2026-11-23 09:00');

    $model = InvoiceReminders::thought($company, $other, $invoice);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(InvoiceReminders::messages($company, CreditNotes::room($company, $invoice)))->toBe([]);
});

it('nabídka z myšlení nad místností: rozhodne dohoda na její zakázce', function (array $agreements, bool $goes) {
    ['company' => $company, 'novak' => $novak, 'room' => $room, 'job' => $job] = QuoteFollowUps::scene();
    $quote = QuoteFollowUps::quote($company, $job, $novak);
    anyOriginAgree($company, $novak, $job, Jobs::create($company, $novak), $agreements);

    anyOriginThinks($company, $room, QuoteFollowUpTemplate::NAME, 'quote', $quote);
    Outbound::dispatch('2026-11-23 10:05');

    expect(anyOriginSent($company, $room, QuoteFollowUpTemplate::NAME))->toBe($goes ? [$job] : []);
})->with('job agreements');

/** Nedoručená zpráva o zakázce `$about` jde znovu e-mailem z myšlení nad `$subject`; vrátí zakázky odeslaných zpráv. */
function anyOriginResent(Company $company, string $room, ?string $about, string $type, string $subject, Closure $agree): array
{
    $failed = Undelivered::message($company, $room);
    Dossiers::patchMessage($failed, ['job_id' => $about]);
    $agree();
    $write = Reply::withToolCall(WriteCustomerTool::NAME, ['resend' => $failed, 'channel' => 'email', 'topic' => 'messages'], id: 'call_resend');
    BlindFake::knows($failed, 'nedoručená zpráva z přípravy testu');
    anyOriginWatch($company, $type, $subject, [$write, ReplyTurns::silent()]);
    Outbound::dispatch('2026-11-09 10:10');

    return anyOriginSent($company, $room, null);
}

it('nedoručená zpráva o zakázce znovu z myšlení nad místností: rozhodne dohoda na té zakázce', function (array $agreements, bool $goes) {
    anyOriginQueue('2026-11-09 10:00');
    [$company, $customer] = Undelivered::shop();
    $job = Jobs::create($company, $customer['person']);
    $agree = fn () => anyOriginAgree($company, $customer['person'], $job, Jobs::create($company, $customer['person']), $agreements);

    expect(anyOriginResent($company, $customer['room'], $job, 'room', $customer['room'], $agree))->toBe($goes ? [$job] : []);
})->with('job agreements');

// Zakázku znovu posílané zprávy dal její záznam, ne ohnisko tahu: řemeslník ji nepotvrzuje, i když nad ní Hlídač přemýšlí (#2537, S3).
it('nedoručená zpráva o zakázce znovu z myšlení nad touž zakázkou: rozhodne dohoda na ní, bez potvrzení zakázky', function (array $agreements, bool $goes) {
    anyOriginQueue('2026-11-09 10:00');
    [$company, $customer] = Undelivered::shop();
    $job = Jobs::create($company, $customer['person']);
    $agree = fn () => anyOriginAgree($company, $customer['person'], $job, Jobs::create($company, $customer['person']), $agreements);

    expect(anyOriginResent($company, $customer['room'], $job, 'job', $job, $agree))->toBe($goes ? [$job] : []);
})->with('job agreements');

// Původní zpráva zakázku nenesla: zakázkou je ta, nad kterou tah přemýšlí, a tu Bára jen navrhuje (#2537, S3).
it('nedoručená zpráva bez zakázky znovu z myšlení nad zakázkou s povolením jen na ní: sama neodejde, jde na kartu', function () {
    anyOriginQueue('2026-11-09 10:00');
    [$company, $customer] = Undelivered::shop();
    $job = Jobs::create($company, $customer['person']);
    $agree = fn () => anyOriginAgree($company, $customer['person'], $job, Jobs::create($company, $customer['person']), [['person', true], ['job', false]]);

    expect(anyOriginResent($company, $customer['room'], null, 'job', $job, $agree))->toBe([])
        ->and(array_filter(Outbound::proposals($company), fn ($card) => $card->type === 'approval'))->toHaveCount(1);
});

it('nedoručená zpráva o zakázce A znovu z myšlení nad zakázkou B: drží ji zákaz na A i na B, povolení na B ji nepustí', function (array $agreements, bool $goes) {
    anyOriginQueue('2026-11-09 10:00');
    [$company, $customer] = Undelivered::shop();
    $job = Jobs::create($company, $customer['person']);
    $other = Jobs::create($company, $customer['person']);
    $agree = fn () => anyOriginAgree($company, $customer['person'], $job, $other, $agreements);

    expect(anyOriginResent($company, $customer['room'], $job, 'job', $other, $agree))->toBe($goes ? [$job] : []);
})->with([
    'bez dohod' => [[], true],
    'zákaz na A' => [[['job', true]], false],
    'zákaz na B' => [[['other', true]], false],
    'zákaz na člověku, povolení na B' => [[['person', true], ['other', false]], false],
    // Pojistka se ptá i na zakázku tahu, jako dřív: povolení na A myšlení nad B nepustí.
    'zákaz na člověku, povolení na A' => [[['person', true], ['job', false]], false],
]);
