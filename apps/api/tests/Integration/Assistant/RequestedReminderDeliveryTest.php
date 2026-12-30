<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Question\Contents\Handoff\Payment\PaymentChoices;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceReminders;
use Tests\Support\Documents\Issuing;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;

/*
 * Kdy odejde připomínka z karty, kterou po „Nezaplatil, připomeň“ založil kód (#1522), když ji řemeslník schválí (#1281;
 * zakladatel 23. 12. 2026: „Ano, hned jako každá schválená zpráva (Doporučeno)“). Jak karta vznikne, je v
 * `PaymentCardAnswersTest`; tatáž pravidla u karty z myšlení ve `WatcherTemplateCardDeliveryTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | schválená ve 22:10, Bára už dnes poslala tři zprávy | odejde hned, bez „Poslat i tak?“ |
 * | totéž s „Ráno v …“, které karta nabídne | odejde ráno |
 * | „Ráno v …“ a zákazník v noci napíše | odejde |
 * | „Ráno v …“ a do rána je zaplaceno / platí „mluvím jen já“ | neodejde |
 * | zákazník do místnosti ještě nenapsal | odejde na zapsaný kontakt |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-05 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->tradesman = Proposals::tradesman($this->company);
    Issuing::bankAccount($this->company);
    $this->invoice = InvoiceReminders::issued($this->company, DocumentDrafts::job($this->company));
    $this->room = CreditNotes::room($this->company, $this->invoice);
});

afterEach(fn () => Outbound::resetClock());

/** Zákazník se v `$asked` ozval k platbě a řemeslník v `$answered` odpoví „Nezaplatil, připomeň“; vrátí kartu, kterou založil kód. */
function requestedReminderCard(object $test, string $asked, string $answered): Proposal
{
    Outbound::at($asked);
    $question = InvoiceReminders::question($test->company, $test->room, $test->invoice);
    InvoiceReminders::consume();
    Outbound::at($answered);
    Proposals::answer($test->company, $test->tradesman, $question, ['option' => PaymentChoices::REMIND]);
    InvoiceReminders::consume();

    return CompanyContext::run($test->company->id, fn () => Proposal::query()->whereNull('turn_id')->where('type', 'approval')->sole());
}

/** Schválí kartu `$card`, s `$morning` volbou „Ráno v …“; vrátí připomínku, kterou zařadila. */
function requestedReminderApproved(object $test, Proposal $card, bool $morning): RoomMessage
{
    expect(Proposals::answer($test->company, $test->tradesman, $card->id, SendAt::chosen($test->company, $card->id, $morning))->ok())->toBeTrue();
    InvoiceReminders::consume();
    $messages = InvoiceReminders::messages($test->company, $test->room);
    expect($messages)->toHaveCount(1);

    return $messages[0];
}

it('schválená ve 22:10 odejde hned i po třech zprávách, které dnes Bára poslala sama; s „Ráno v …“ až ráno', function (bool $morning) {
    Outbound::at('2026-11-24 10:00');
    foreach (range(1, 3) as $ignored) {
        Outbound::send($this->company, $this->room, new ReminderTemplate, InitiatedBy::Assistant);
    }
    // Převzetí po jedné: další zpráva čeká, dokud se rozhoduje o oznámení AI v první.
    foreach (['10:05', '10:06', '10:07'] as $time) {
        Outbound::dispatch("2026-11-24 {$time}");
    }
    $card = requestedReminderCard($this, '2026-11-24 22:00', '2026-11-24 22:10');
    $offered = CompanyContext::run($this->company->id, fn () => app(CustomerReplyCommand::class)->morning($card->payload['command']['input'], $card));

    $message = requestedReminderApproved($this, $card, $morning);
    Outbound::dispatch('2026-11-24 22:15');
    $night = Outbound::message($this->company, $message->id);
    Outbound::dispatch('2026-11-25 09:00');
    InvoiceReminders::consume();

    expect($offered)->not->toBeNull()
        ->and($night)->status->toBe($morning ? OutboundStatus::Queued : OutboundStatus::Sent)
        ->initiated_by->toBe(InitiatedBy::Tradesman)->author_kind->toBe(AuthorKind::Assistant)
        ->and(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(array_filter(Outbound::proposals($this->company), fn (Proposal $proposal) => isset($proposal->payload['withdrawal'])))->toBe([]);
})->with(['hned' => false, 'Ráno v …' => true]);

it('s „Ráno v …“: zpráva zákazníka ji nezastaví, zaplacená faktura a „mluvím jen já“ ano', function (Closure $meanwhile, OutboundStatus $status, ?string $reason) {
    $message = requestedReminderApproved($this, requestedReminderCard($this, '2026-11-24 22:00', '2026-11-24 22:10'), morning: true);
    Outbound::at('2026-11-24 22:30');
    $meanwhile($this);

    Outbound::dispatch('2026-11-25 09:00');

    expect(Outbound::message($this->company, $message->id))->status->toBe($status)->status_reason->toBe($reason);
})->with([
    'zákazník napsal' => [fn (object $test) => Outbound::write($test->company, ['room' => $test->room, 'input' => '', 'person' => (string) Outbound::roomPerson($test->company, $test->room)]), OutboundStatus::Sent, null],
    'zaplaceno' => [fn (object $test) => CompanyActions::run($test->company, new RecordManualPayment($test->invoice, InvoiceReminders::PAYABLE), actor: Actor::tradesman($test->company->id, $test->tradesman)), OutboundStatus::Withdrawn, 'invoice_not_open'],
    'mluvím jen já' => [fn (object $test) => Outbound::silent($test->company, (string) Outbound::roomPerson($test->company, $test->room)), OutboundStatus::Withdrawn, 'silent_mode'],
]);

it('zákazníkovi, který do místnosti ještě nenapsal, odejde na zapsaný kontakt', function () {
    DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', $this->room)->delete();

    $message = requestedReminderApproved($this, requestedReminderCard($this, '2026-11-24 10:00', '2026-11-24 10:05'), morning: false);
    Outbound::dispatch('2026-11-24 10:10');

    expect(Outbound::message($this->company, $message->id))->status->toBe(OutboundStatus::Sent)->channel->toBe('sms');
});
