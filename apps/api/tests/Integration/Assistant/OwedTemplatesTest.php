<?php

use App\Domain\Appointments\Confirmations\UnheardConfirmations;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\Owed\OwedTemplates;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Dluží se zákazníkovi šablona (#1182, #227)? Jedno pravidlo pro tah se zákazníkem i pro šablonu, kterou zahajuje
 * myšlení. Šev 2 nad skutečnou frontou odchozích zpráv (`reply_to_id`), bez modelu.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník napsal a nic nedostal | dluží se |
 * | šablona k téže zprávě čeká, odešla, je vrácená řemeslníkem nebo stažená s rozhodnutím nebo kartou | nedluží se |
 * | šablona k téže zprávě nedoručená nebo stažená vrácením přiřazení (`room_unassigned`, review #1277 S1) | dluží se znovu |
 * | zákazník má slib (předání nebo potvrzení přijetí), karta řemeslníkovi čeká (v místnosti nebo nad jeho zakázkou) a napsal znovu | druhý slib se nedluží |
 * | totéž bez čekající karty | dluží se |
 * | karta z téhož tahu čeká | nepočítá se, dluží se; nástupce dřívější karty z téhož tahu se počítá, nedluží se |
 * | k téže zprávě vrácená jiná šablona | pokusem o tuhle šablonu není, dluží se |
 * | zákazník už na zprávu reakci má (jinou šablonu) | nedluží se |
 * | totéž, ale v místnosti je potvrzený termín, o kterém zákazník neví (#793) | dluží se |
 * | zákaz kontaktu u původu, který ho drží | nedluží se, `refused()`; odpověď ani šablona bez původu zastavené nejsou |
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    // Zpráva zákazníka spustí tah a člen firmy joby na rod a pády jména; předmětem tu nejsou.
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
});

function owedTemplate(Company $company, string $room, string $template, string $replyTo, InitiatedBy $origin = InitiatedBy::Handoff, ?string $turnId = null): bool
{
    return CompanyContext::run($company->id, fn (): bool => app(OwedTemplates::class)->owed($room, $template, $origin, $replyTo, $turnId));
}

function owedStatus(string $messageId, OutboundStatus $status, ?string $reason = null): void
{
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $messageId)->update(['status' => $status->value, 'status_reason' => $reason]);
}

it('zákazník napsal a nic nedostal: potvrzení přijetí se mu dluží', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company);

    expect(owedTemplate($company, $customer['room'], ReceiptConfirmationTemplate::NAME, $customer['input']))->toBeTrue();
});

it('potvrzení k téže zprávě už je: nedluží se, ani vrácené či stažené; nedoručené a stažené vrácením přiřazení znovu ano', function (?OutboundStatus $status, bool $owed, ?string $reason = null) {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company);
    $sent = Outbound::send($company, $customer['room'], new ReceiptConfirmationTemplate, InitiatedBy::Handoff, $customer['input']);
    expect($sent->ok())->toBeTrue();
    if ($status !== null) {
        owedStatus(Outbound::queued($company, $sent)->id, $status, $reason);
    }

    expect(owedTemplate($company, $customer['room'], ReceiptConfirmationTemplate::NAME, $customer['input']))->toBe($owed);
})->with([
    'čeká' => [null, false],
    'odeslané' => [OutboundStatus::Sent, false],
    'vrácené řemeslníkem' => [OutboundStatus::Undone, false],
    'stažené' => [OutboundStatus::Withdrawn, false],
    'stažené stropem' => [OutboundStatus::Withdrawn, false, 'initiated_limit'],
    'stažené vrácením přiřazení' => [OutboundStatus::Withdrawn, true, UnassignRoom::REPLY_WITHDRAWN],
    'nedoručené' => [OutboundStatus::Failed, true],
]);

it('zákazník má slib, karta čeká a napsal znovu: druhý slib v žádné podobě nedostane, bez karty ano', function (string $first, string $second, ?string $card) {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company);
    match ($card) {
        'room' => Proposals::question($company, $customer['room']),
        // Karta nad zakázkou zákazníka (myšlení nad zakázkou, review #1261 L2) se počítá i v rozhovoru se zákazníkem.
        'job' => Proposals::raise($company, 'question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 'v pátek']], Jobs::create($company, $customer['person']), subjectType: 'job'),
        null => null,
    };
    $promise = $first === HandoffTemplate::NAME ? new HandoffTemplate : new ReceiptConfirmationTemplate;
    expect(Outbound::send($company, $customer['room'], $promise, InitiatedBy::Handoff, $customer['input'])->ok())->toBeTrue();
    $again = Outbound::write($company, $customer);

    expect(owedTemplate($company, $customer['room'], $second, $again))->toBe($card === null);
})->with([
    'předání, pak potvrzení' => [HandoffTemplate::NAME, ReceiptConfirmationTemplate::NAME],
    'potvrzení, pak předání' => [ReceiptConfirmationTemplate::NAME, HandoffTemplate::NAME],
    'potvrzení, pak potvrzení' => [ReceiptConfirmationTemplate::NAME, ReceiptConfirmationTemplate::NAME],
])->with(['karta čeká' => 'room', 'karta nad zakázkou zákazníka čeká' => 'job', 'bez karty' => null]);

it('karta z téhož tahu slib nezadrží, nástupce dřívější karty ano', function (bool $successor) {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company);
    if ($successor) {
        $earlier = Proposals::supersededByAssistant($company, $customer['room']);
        $card = Proposals::load($company, (string) CompanyContext::run($company->id, fn () => Proposal::query()->where('supersedes_id', $earlier)->value('id')));
    } else {
        $card = Proposals::load($company, Proposals::question($company, $customer['room']));
    }
    expect(Outbound::send($company, $customer['room'], new HandoffTemplate, InitiatedBy::Handoff, $customer['input'])->ok())->toBeTrue();
    $again = Outbound::write($company, $customer);

    expect(owedTemplate($company, $customer['room'], ReceiptConfirmationTemplate::NAME, $again, turnId: $card->turn_id))->toBe(! $successor);
})->with(['karta z téhož tahu' => false, 'nástupce dřívější karty' => true]);

it('jiná šablona k téže zprávě, kterou řemeslník vrátil, není pokusem o tuhle', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company);
    $sent = Outbound::send($company, $customer['room'], new HandoffTemplate, InitiatedBy::Handoff, $customer['input']);
    owedStatus(Outbound::queued($company, $sent)->id, OutboundStatus::Undone);

    expect(owedTemplate($company, $customer['room'], HandoffTemplate::NAME, $customer['input']))->toBeFalse()
        ->and(owedTemplate($company, $customer['room'], ReceiptConfirmationTemplate::NAME, $customer['input']))->toBeTrue();
});

it('zákazník na zprávu reakci už má: jiná šablona se k ní nedluží', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company);
    expect(Outbound::send($company, $customer['room'], new HandoffTemplate, InitiatedBy::Handoff, $customer['input'])->ok())->toBeTrue();

    expect(owedTemplate($company, $customer['room'], ReceiptConfirmationTemplate::NAME, $customer['input']))->toBeFalse();
});

it('termín, o kterém zákazník neví: šablona se dluží, i když na zprávu reakci už má (#793)', function () {
    Outbound::at('2026-11-09 10:00');
    app(EventConsumers::class)->run();
    $scene = Appointments::scene();
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
    // Bára termín podrží, řemeslník ho potvrdí a potvrzení zákazníkovi čeká ve frontě.
    $appointment = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    expect($scene->confirm($scene->tradesman(), $appointment)->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    // Zákazník napíše dřív, než potvrzení odejde, a na zprávu dostane reakci bez termínu.
    Outbound::at('2026-11-09 10:01');
    $input = (string) Rooms::sms($scene->company, '777123456', 'A vezmete i lištu?')->messageId;
    expect(Outbound::send($scene->company, $room, new HandoffTemplate, InitiatedBy::Handoff, $input)->ok())->toBeTrue();

    expect(CompanyContext::run($scene->company->id, fn () => array_column(app(UnheardConfirmations::class)->appointments($room), 'id')))->toBe([$appointment])
        ->and(owedTemplate($scene->company, $room, ReceiptConfirmationTemplate::NAME, $input))->toBeTrue();
});

it('zákaz kontaktu: šablona s původem, který ho drží, se nedluží', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company);
    $refused = fn (): bool => CompanyContext::run($company->id, fn (): bool => app(OwedTemplates::class)->refused($customer['room'], InitiatedBy::Assistant));
    expect($refused())->toBeFalse();

    expect(CompanyActions::run($company, new SetContactRefusal($customer['person'], true))->ok())->toBeTrue();

    expect($refused())->toBeTrue()
        ->and(CompanyContext::run($company->id, fn (): bool => app(OwedTemplates::class)->refused($customer['room'], null)))->toBeFalse()
        ->and(CompanyContext::run($company->id, fn (): bool => app(OwedTemplates::class)->refused($customer['room'], InitiatedBy::Reply)))->toBeFalse()
        ->and(owedTemplate($company, $customer['room'], ReceiptConfirmationTemplate::NAME, $customer['input'], InitiatedBy::Assistant))->toBeFalse();
});
