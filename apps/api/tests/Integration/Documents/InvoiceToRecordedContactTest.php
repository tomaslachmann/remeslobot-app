<?php

use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Numbers\AssistantNumbers;
use App\Domain\Company\Numbers\Configured\ConfiguredAssistantNumbers;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\PersonRoom;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Rooms;

/*
 * Zpráva s odkazem do portálu zákazníkovi, který ještě nenapsal (#1921, zakladatel 11. 12. 2026: „vzdy poslat na
 * kontakt to nedava smysl jinak.“). Zákazník zakázky má zapsané číslo, ale místnost nemá (karta vzniká v místnosti,
 * která už člověku nepatří). Ostatní pravidla odeslání faktury zkouší `InvoiceSendTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník jen se zapsaným číslem | karta nabídne SMS; souhlas mu založí místnost a zpráva `invoice_issued` s odkazem v ní odejde SMS bez vstupu, na který by odpovídala; věta „Odkaz na ni odchází zákazníkovi SMS.“; SMS začne oznámením AI s firmou (#1591) |
 * | zákazník bez místnosti i bez kontaktu | karta bez kanálu („… nemám kudy poslat.“); nic neodejde, odkaz ani místnost nevznikne |
 * | zákazník bez místnosti, kontakt má, ale teď na něj psát nejde (#2035) | karta bez kanálu, `unreachable`; nic neodejde; věta „Zákazníkovi neodešla: kontakt má, ale teď na něj poslat nejde. Odkaz do portálu mu můžeš poslat sám přes Sdílet v aplikaci.“ |
 * | zákazník s ověřeným číslem, firma bez čísla Báry (#2035) | karta bez kanálu, `unreachable`, „… Zákazníkovi ji teď nemám kudy poslat, i když kontakt má. Odkaz do portálu mu můžeš poslat sám přes Sdílet v aplikaci.“; nic neodejde; věta „Zákazníkovi neodešla: kontakt má, ale teď na něj poslat nejde. Odkaz do portálu mu můžeš poslat sám přes Sdílet v aplikaci.“ |
 * | člověka už nejde načíst | důvod `NO_CONTACT` |
 * | zákazník bez místnosti řekl „nepište mi“ | karta bez kanálu, `customer_refused`; nic neodejde, místnost nevznikne |
 * | číslo zmizí mezi kartou a souhlasem | hranice zprávu odmítne (`unreachable_channel`), založená místnost se vrátí s ní |
 * | faktura bez zakázky (`documents.job_id = null`) na zákazníka bez místnosti | SMS odejde, odkaz do portálu je na člověka (review #1924) |
 * | exekutor odpověď zpracuje znovu (týž klíč) | jedna místnost, jedna zpráva, jeden odkaz |
 * | zákazník se mezi kartou a souhlasem sloučí s jiným (`person_merged`) | místnost nevznikne, nic neodejde, `no_contact` |
 * | zákazník řekne „nepište mi“ mezi kartou a souhlasem | nic neodejde, místnost nevznikne, `customer_refused` |
 * | zákazník na první SMS odpoví | odpověď přistane v založené místnosti, druhá nevznikne |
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
    $this->customerRooms = fn (): int => CompanyContext::run($this->company->id, fn () => DB::table('rooms')->where('person_id', $this->customer)->count());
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

it('zákazník bez místnosti, kontakt má, ale teď na něj psát nejde: věta souhlasu neřekne „nemá kontakt“ (#2035)', function () {
    CompanyActions::run($this->company, new RunStatement('delete from person_identifiers where person_id = ?', [$this->customer]));
    // Kontakt, který o sobě zákazník uvedl sám: zapsaný je, ale nic na něj nechodí.
    CompanyActions::run($this->company, new RunStatement('update persons set unverified_contacts = ? where id = ?', ['{"phone":"+420777000111"}', $this->customer]));
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);

    CreditNotes::approveCard($this->company, $proposal);

    expect([$raised->payload['command']['input']['channel'], $raised->payload['command']['input']['preview']['unsent']])->toBe([null, 'unreachable'])
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company), ($this->customerRoom)()])->toBe([[], 0, null])
        ->and(($this->spoken)($proposal))->toBe(RECORDED_CONTACT_ISSUED.' Zákazníkovi neodešla: kontakt má, ale teď na něj poslat nejde. Odkaz do portálu mu můžeš poslat sám přes Sdílet v aplikaci.');
});

it('zákazník s ověřeným číslem ve firmě bez čísla Báry: karta i věta souhlasu řeknou, že kontakt má, nic neodejde (#2035)', function () {
    // Firma bez čísla parťáka: SMS nenabízí, ověřené číslo zákazníka zůstává.
    app()->instance(AssistantNumbers::class, app(ConfiguredAssistantNumbers::class));
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);

    CreditNotes::approveCard($this->company, $proposal);

    expect([$raised->payload['command']['input']['channel'], $raised->payload['command']['input']['preview']['unsent']])->toBe([null, 'unreachable'])
        ->and($raised->payload['text'] ?? null)->toBe('Vystavit fakturu na 2 800 Kč (Jan Novák)? Zákazníkovi ji teď nemám kudy poslat, i když kontakt má. Odkaz do portálu mu můžeš poslat sám přes Sdílet v aplikaci.')
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company), ($this->customerRoom)()])->toBe([[], 0, null])
        ->and(($this->spoken)($proposal))->toBe(RECORDED_CONTACT_ISSUED.' Zákazníkovi neodešla: kontakt má, ale teď na něj poslat nejde. Odkaz do portálu mu můžeš poslat sám přes Sdílet v aplikaci.');
});

it('člověk, kterého už nejde načíst: důvod je „nemá kontakt“, ne „nejde psát“ (#2035)', function () {
    expect(ReachableRoom::refusalOf(null))->toBe(PersonRoom::NO_CONTACT);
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

it('SMS s odkazem do portálu člověku, který nikdy nepsal, začne oznámením AI s firmou (#1591)', function () {
    CreditNotes::approveCard($this->company, ($this->card)());
    [$message] = InvoiceMessages::sent($this->company);
    Outbound::dispatch('2026-11-26 10:05');

    expect(Outbound::message($this->company, $message->id))->status->toBe(OutboundStatus::Sent)
        ->body->toStartWith('Dobrý den, jsem Bára, AI asistentka řemeslníka z firmy Hájek. ');
});

it('faktura bez zakázky na zákazníka bez místnosti: SMS odejde a odkaz do portálu je na člověka', function () {
    CompanyActions::run($this->company, new RunStatement('update documents set job_id = null, person_id = ? where id = ?', [$this->customer, $this->draft]));
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal);
    [$message] = InvoiceMessages::sent($this->company);
    $room = ($this->customerRoom)();
    $url = (string) app(PortalLinks::class)->messageUrl($this->company->id, (string) $message->link_ref, (string) $room);
    $link = app(PortalLinks::class)->open(Str::afterLast($url, '/p/'));

    expect([$message->room_id, $message->channel, $message->reply_to_id])->toBe([$room, 'sms', null])
        ->and($room)->not->toBeNull()
        ->and([$link?->job_id, $link?->person_id])->toBe([null, $this->customer])
        ->and(($this->spoken)($proposal))->toBe(RECORDED_CONTACT_ISSUED.' Odkaz na ni odchází zákazníkovi SMS.');
});

it('exekutor odpověď zpracuje znovu: jedna místnost, jedna zpráva a jeden odkaz', function () {
    CreditNotes::approveCard($this->company, ($this->card)());

    InvoiceMessages::reexecute($this->company);

    expect([($this->customerRooms)(), count(InvoiceMessages::sent($this->company)), InvoiceMessages::portalLinks($this->company)])->toBe([1, 1, 1]);
});

it('zákazník se mezi kartou a souhlasem sloučí s jiným: místnost nevznikne a nic neodejde', function () {
    $proposal = ($this->card)();
    $into = People::create($this->company, 'Jan Novák mladší', '777999111');
    CompanyActions::run($this->company, new RunStatement('insert into person_merges (id, company_id, from_person_id, into_person_id, merged_by, created_at, updated_at) values (gen_random_uuid(), ?, ?, ?, gen_random_uuid(), now(), now())', [$this->company->id, $this->customer, $into]));

    CreditNotes::approveCard($this->company, $proposal);

    expect([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company), ($this->customerRooms)()])->toBe([[], 0, 0])
        ->and(($this->spoken)($proposal))->toBe(RECORDED_CONTACT_ISSUED.' Zákazníkovi neodešla: nemá kontakt, kudy mu ji poslat.');
});

it('zákazník bez místnosti řekne „nepište mi“ mezi kartou a souhlasem: nic neodejde a místnost nevznikne', function () {
    $proposal = ($this->card)();
    expect(CompanyActions::run($this->company, new SetContactRefusal($this->customer, true))->ok())->toBeTrue();

    CreditNotes::approveCard($this->company, $proposal);

    expect([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company), ($this->customerRooms)()])->toBe([[], 0, 0])
        ->and(($this->spoken)($proposal))->toBe(RECORDED_CONTACT_ISSUED.' Zákazníkovi neodešla: řekl, ať mu nepíšeme.');
});

it('zákazník na první SMS odpoví: odpověď přistane v založené místnosti a druhá nevznikne', function () {
    CreditNotes::approveCard($this->company, ($this->card)());
    $room = ($this->customerRoom)();
    $phone = (string) CompanyContext::run($this->company->id, fn () => DB::table('person_identifiers')->where('person_id', $this->customer)->where('type', 'phone')->value('value_normalized'));

    $reply = Rooms::sms($this->company, $phone, 'Děkuji, zaplatím.');

    expect([(string) $reply->roomId, ($this->customerRooms)()])->toBe([$room, 1])
        ->and(CompanyContext::run($this->company->id, fn () => RoomMessage::query()->findOrFail($reply->messageId)->room_id))->toBe($room);
});
