<?php

use App\Domain\Actions\SignatureVerifier;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Zpráva s odkazem do portálu zákazníkovi, který ještě nenapsal (#1921, zakladatel 11. 12. 2026: „vzdy poslat na
 * kontakt to nedava smysl jinak.“). Zákazník zakázky má zapsané číslo, ale místnost nemá (karta vzniká v místnosti,
 * která už člověku nepatří). Ostatní pravidla odeslání faktury zkouší `InvoiceSendTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník jen se zapsaným číslem | karta nabídne SMS; souhlas mu založí místnost a zpráva `invoice_issued` s odkazem v ní odejde SMS bez vstupu, na který by odpovídala; věta „Odkaz na ni odchází zákazníkovi SMS.“ |
 * | zákazník bez místnosti i bez kontaktu | karta bez kanálu („… nemám kudy poslat.“); nic neodejde, odkaz ani místnost nevznikne |
 * | zákazník bez místnosti řekl „nepište mi“ | karta bez kanálu, `customer_refused`; nic neodejde, místnost nevznikne |
 * | číslo zmizí mezi kartou a souhlasem | hranice zprávu odmítne (`unreachable_channel`), založená místnost se vrátí s ní |
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    Proposals::registerTestModules();
    InvoiceMessages::realOutbound();
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    Outbound::at('2026-11-26 10:00');
    $this->company = Companies::create('Hájek');
    $this->draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $this->room = CreditNotes::room($this->company, $this->draft);
    $this->customer = (string) CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', DocumentDrafts::load($this->company, $this->draft)->job_id)->value('customer_person_id'));
    // Místnost karty člověku nepatří: zákazník zakázky zůstane jen se zapsaným číslem, bez místnosti.
    CompanyActions::run($this->company, new RunStatement('update rooms set person_id = null where id = ?', [$this->room]));
    $this->card = fn (): string => Proposals::approval($this->company, $this->room, ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($this->company, $this->draft)], text: null);
    $this->spoken = fn (string $proposal): ?string => CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($proposal)));
    $this->customerRoom = fn (): ?string => CompanyContext::run($this->company->id, fn () => RoomCustomer::roomIdOfPerson($this->customer));
});

const RECORDED_CONTACT_ISSUED = 'Schváleno, je to hotové. Faktura 2026000001 (Jan Novák) je vystavená na 2 800 Kč se splatností 10. prosince.';

it('zákazník jen se zapsaným číslem: souhlas mu založí místnost a SMS s odkazem do portálu odejde', function () {
    expect(($this->customerRoom)())->toBeNull();
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);

    CreditNotes::approveCard($this->company, $proposal);
    [$message] = InvoiceMessages::sent($this->company);
    $room = ($this->customerRoom)();

    expect($raised->payload['text'] ?? null)->toBe('Vystavit fakturu na 2 800 Kč (Jan Novák) a poslat ji zákazníkovi SMS?')
        ->and($raised->payload['command']['input']['channel'])->toBe('sms')
        ->and($room)->not->toBeNull()->not->toBe($this->room)
        ->and([$message->room_id, $message->channel, $message->reply_to_id, $message->initiated_by, $message->template, $message->status])
        ->toBe([$room, 'sms', null, InitiatedBy::Tradesman, InvoiceIssuedTemplate::NAME, OutboundStatus::Queued])
        ->and(InvoiceMessages::portalLinks($this->company))->toBe(1)
        ->and(($this->spoken)($proposal))->toBe(RECORDED_CONTACT_ISSUED.' Odkaz na ni odchází zákazníkovi SMS.');
});

it('zákazník bez místnosti i bez kontaktu: nic neodejde a místnost nevznikne', function () {
    CompanyActions::run($this->company, new RunStatement('delete from person_identifiers where person_id = ?', [$this->customer]));
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);

    CreditNotes::approveCard($this->company, $proposal);

    expect($raised->payload['text'] ?? null)->toBe('Vystavit fakturu na 2 800 Kč (Jan Novák)? Zákazníkovi ji nemám kudy poslat.')
        ->and([$raised->payload['command']['input']['channel'], $raised->payload['command']['input']['preview']['unsent']])->toBe([null, 'no_contact'])
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company), ($this->customerRoom)()])->toBe([[], 0, null])
        ->and(($this->spoken)($proposal))->toBe(RECORDED_CONTACT_ISSUED.' Zákazníkovi neodešla: nemá kontakt, kudy mu ji poslat.');
});

it('zákazník bez místnosti řekl „nepište mi“: nic neodejde a místnost nevznikne', function () {
    expect(CompanyActions::run($this->company, new SetContactRefusal($this->customer, true))->ok())->toBeTrue();
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);

    CreditNotes::approveCard($this->company, $proposal);

    expect([$raised->payload['command']['input']['channel'], $raised->payload['command']['input']['preview']['unsent']])->toBe([null, 'customer_refused'])
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company), ($this->customerRoom)()])->toBe([[], 0, null])
        ->and(($this->spoken)($proposal))->toBe(RECORDED_CONTACT_ISSUED.' Zákazníkovi neodešla: řekl, ať mu nepíšeme.');
});

it('číslo zmizí mezi kartou a souhlasem: zpráva neodejde a založená místnost se s ní vrátí', function () {
    $proposal = ($this->card)();
    CompanyActions::run($this->company, new RunStatement('delete from person_identifiers where person_id = ?', [$this->customer]));

    CreditNotes::approveCard($this->company, $proposal);

    expect([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company), ($this->customerRoom)()])->toBe([[], 0, null])
        ->and(($this->spoken)($proposal))->toBe(RECORDED_CONTACT_ISSUED.' Zákazníkovi neodešla: kanálem z karty mu ji teď doručit nejde.');
});
