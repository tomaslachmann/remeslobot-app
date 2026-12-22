<?php

use App\Domain\Actions\SignatureVerifier;
use App\Domain\Assistant\Tools\ProposeCreditNote\CreditNoteSending;
use App\Domain\CustomerPortal\Documents\PortalDocuments;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Issued\CreditNoteIssuedTemplate;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Steps\AssistantStep;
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
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Odeslání vystaveného dobropisu zákazníkovi (#1447): týž souhlas s kartou, který dobropis vystaví, pošle zákazníkovi
 * zprávu s odkazem do portálu stejnou cestou jako fakturu (#277, `InvoiceSendTest`, sdílená `PortalMessages`). Pravidla
 * karty a vystavení zkouší `CreditNoteCardTest`. Exekutor návrhů je konzument logu, proto se skutečným commitem; fronta
 * odchozích zpráv skutečná, bez rozeslání jobem. Faktura z tabulky testů #54 (15 130 Kč), dobropis „o hodinu víc“
 * (−650 Kč); zákazník píše SMS.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | souhlas, zákazník má kanál | zpráva šablonou `credit_note_issued` kanálem z karty, původ `tradesman`: „Posílám vám dobropis na 650 Kč k faktuře 2026000001. …“ a odkaz do portálu zakázky, který dobropis ukazuje; krok v deníku; věta souhlasu „Odkaz na něj odchází zákazníkovi SMS.“ |
 * | zákazník řekl „nepište mi“ před kartou | vstup karty bez kanálu s důvodem `preview.unsent` `customer_refused`, text „… Zákazník řekl, ať mu nepíšeme, takže ho jen vystavím.“; dobropis vystavený, nic neodejde, věta „Zákazníkovi neodešel: řekl, ať mu nepíšeme.“ |
 * | zákazník řekl „nepište mi“ až po kartě s kanálem | dobropis vystavený, nic neodejde, táž věta |
 * | zákazník nemá kontakt | vstup karty bez kanálu s `preview.unsent` `no_contact`, text „… Zákazníkovi ho nemám kudy poslat.“; věta „Zákazníkovi neodešel: nemá kontakt, kudy mu ho poslat.“ |
 * | zákazník kontakt má, ale teď na něj psát nejde (#2035) | vstup karty bez kanálu s `preview.unsent` `unreachable`, text „… Zákazníkovi ho teď nemám kudy poslat, i když kontakt má. Odkaz do portálu mu můžeš poslat sám přes Sdílet v aplikaci.“; Bára dostane, že se na kontakt neptá; věta „Zákazníkovi neodešel: kontakt má, ale teď na něj poslat nejde. Odkaz do portálu mu můžeš poslat sám přes Sdílet v aplikaci.“ |
 * | kontakt přibude mezi kartou bez kanálu a souhlasem | dobropis vystavený, nic neodejde (karta odeslání neslibovala); věta „Zákazníkovi neodešel: když karta vznikla, nebylo kudy mu ho poslat. Teď už mu psát jde.“ |
 * | zákazník bez místnosti, jen se zapsaným číslem | karta nabídne SMS; souhlas mu založí místnost a zpráva s dobropisem v ní odejde SMS (#1921, `InvoiceToRecordedContactTest`) |
 * | dobropis k faktuře bez zakázky (#1904) | táž zpráva s odkazem na člověka |
 * | exekutor odpověď zpracuje znovu | druhou zprávu nezařadí a druhý odkaz nevydá |
 * | podpis v noci | dobropis vystavený hned, zpráva počká na ráno; věta „Odkaz na něj odejde zákazníkovi SMS ve středu 2. prosince v 8:00.“ |
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    Proposals::registerTestModules();
    InvoiceMessages::realOutbound();
    // Exekutor návrhů si ověřovač podpisů vezme při prvním použití, proto falešný hned na začátku.
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    Outbound::at('2026-11-26 10:00');
    $this->company = Companies::create('Hájek');
    $this->invoice = CreditNotes::invoice($this->company);
    $this->credit = CreditNotes::draft($this->company, $this->invoice);
    $this->room = CreditNotes::room($this->company, $this->invoice);
    $this->customer = (string) CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', DocumentDrafts::load($this->company, $this->invoice)->job_id)->value('customer_person_id'));
    // Karta tak, jak ji založí nástroj: kanál a důvod z dnešního stavu zákazníka.
    $this->card = fn (): string => Proposals::approval($this->company, $this->room, CreditNotes::card($this->credit, CompanyContext::run($this->company->id, fn () => CreditNoteSending::input(Document::query()->findOrFail($this->invoice)))), text: null);
    $this->spoken = fn (string $proposal): ?string => CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($proposal)));
    $this->refuse = fn () => expect(CompanyActions::run($this->company, new SetContactRefusal($this->customer, true))->ok())->toBeTrue();
    $this->link = function (object $message) {
        $url = (string) app(PortalLinks::class)->messageUrl($this->company->id, (string) $message->link_ref, $this->room);

        return app(PortalLinks::class)->open(Str::afterLast($url, '/p/'));
    };
});

const CREDIT_SEND_ISSUED = 'Schváleno, je to hotové. Dobropis D2026000001 k faktuře 2026000001 je vystavený, zbývá zaplatit 14 480 Kč.';

it('souhlas pošle zákazníkovi kanálem z karty odkaz do portálu, který dobropis ukazuje', function () {
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal);
    // Krok zprávy v deníku zapíše konzument z události zařazení, která vznikla až v běhu exekutoru.
    app(EventConsumers::class)->run();
    [$message] = InvoiceMessages::sent($this->company);
    $link = ($this->link)($message);
    $job = DocumentDrafts::load($this->company, $this->invoice)->job_id;

    expect([$message->room_id, $message->channel, $message->initiated_by, $message->template, $message->link_kind])->toBe([$this->room, 'sms', InitiatedBy::Tradesman, CreditNoteIssuedTemplate::NAME, PortalMessageLink::NAME])
        ->and($message->status)->toBe(OutboundStatus::Queued)
        ->and($message->body)->toBe('Posílám vám dobropis na 650 Kč k faktuře 2026000001. Dobropis i PDF najdete tady: [odkaz do portálu]')
        ->and([$link?->job_id, $link?->person_id])->toBe([$job, $this->customer])
        ->and($link === null ? [] : CompanyContext::run($this->company->id, fn () => PortalDocuments::idsOf($link)))->toContain($this->credit)
        ->and(CompanyContext::run($this->company->id, fn () => AssistantStep::query()->where('result->message_id', $message->id)->exists()))->toBeTrue()
        ->and(($this->spoken)($proposal))->toBe(CREDIT_SEND_ISSUED.' Odkaz na něj odchází zákazníkovi SMS.');
});

it('zákazník řekl „nepište mi“ před kartou: karta kanál neslibuje, dobropis se jen vystaví', function () {
    ($this->refuse)();
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);

    CreditNotes::approveCard($this->company, $proposal);

    expect($raised->payload['text'] ?? null)->toBe('Vystavit dobropis na -650 Kč k faktuře 2026000001 (Jan Novák) s důvodem opravy „Účtováno o hodinu víc.“? Zákazník řekl, ať mu nepíšeme, takže ho jen vystavím.')
        ->and([$raised->payload['command']['input']['channel'], $raised->payload['command']['input']['preview']['unsent']])->toBe([null, 'customer_refused'])
        ->and(DocumentDrafts::load($this->company, $this->credit)->state)->toBe(Document::ISSUED)
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe(CREDIT_SEND_ISSUED.' Zákazníkovi neodešel: řekl, ať mu nepíšeme.');
});

it('zákazník řekl „nepište mi“ až po kartě s kanálem: dobropis se vystaví a nic neodejde', function () {
    $proposal = ($this->card)();
    ($this->refuse)();

    CreditNotes::approveCard($this->company, $proposal);

    expect(DocumentDrafts::load($this->company, $this->credit)->state)->toBe(Document::ISSUED)
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe(CREDIT_SEND_ISSUED.' Zákazníkovi neodešel: řekl, ať mu nepíšeme.');
});

it('zákazník bez kontaktu: karta řekne, že dobropis nemá kudy poslat; souhlas ho jen vystaví', function () {
    CompanyActions::run($this->company, new RunStatement('update room_messages set sender_identifier_id = null where room_id = ?', [$this->room]));
    CompanyActions::run($this->company, new RunStatement('delete from person_identifiers where person_id = ?', [$this->customer]));
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);

    CreditNotes::approveCard($this->company, $proposal);

    expect($raised->payload['text'] ?? null)->toBe('Vystavit dobropis na -650 Kč k faktuře 2026000001 (Jan Novák) s důvodem opravy „Účtováno o hodinu víc.“? Zákazníkovi ho nemám kudy poslat.')
        ->and([$raised->payload['command']['input']['channel'], $raised->payload['command']['input']['preview']['unsent']])->toBe([null, 'no_contact'])
        ->and(DocumentDrafts::load($this->company, $this->credit)->state)->toBe(Document::ISSUED)
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe(CREDIT_SEND_ISSUED.' Zákazníkovi neodešel: nemá kontakt, kudy mu ho poslat.');
});

it('zákazník kontakt má, ale teď na něj psát nejde: karta, Bára ani věta souhlasu neřeknou „nemá kontakt“ (#2035)', function () {
    CompanyActions::run($this->company, new RunStatement('update room_messages set sender_identifier_id = null where room_id = ?', [$this->room]));
    CompanyActions::run($this->company, new RunStatement('delete from person_identifiers where person_id = ?', [$this->customer]));
    // Kontakt, který o sobě zákazník uvedl sám: zapsaný je, ale nic na něj nechodí.
    CompanyActions::run($this->company, new RunStatement('update persons set unverified_contacts = ? where id = ?', ['{"phone":"+420777000111"}', $this->customer]));
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);

    CreditNotes::approveCard($this->company, $proposal);

    expect($raised->payload['text'] ?? null)->toBe('Vystavit dobropis na -650 Kč k faktuře 2026000001 (Jan Novák) s důvodem opravy „Účtováno o hodinu víc.“? Zákazníkovi ho teď nemám kudy poslat, i když kontakt má. Odkaz do portálu mu můžeš poslat sám přes Sdílet v aplikaci.')
        ->and([$raised->payload['command']['input']['channel'], $raised->payload['command']['input']['preview']['unsent']])->toBe([null, 'unreachable'])
        ->and(CreditNoteSending::said($raised->payload['command']['input']))->toBe(' Zákazník kontakt má, ale teď na něj dobropis poslat nejde, takže se po souhlasu jen vystaví: řekni to řemeslníkovi. Na kontakt se neptej, zapsaný už má, a odkaz do své zprávy nepiš: řekni řemeslníkovi, že odkaz do portálu mu může poslat sám přes Sdílet v aplikaci.')
        ->and(DocumentDrafts::load($this->company, $this->credit)->state)->toBe(Document::ISSUED)
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe(CREDIT_SEND_ISSUED.' Zákazníkovi neodešel: kontakt má, ale teď na něj poslat nejde. Odkaz do portálu mu můžeš poslat sám přes Sdílet v aplikaci.');
});

it('kontakt přibude mezi kartou bez kanálu a souhlasem: dobropis se jen vystaví a věta neřekne, že kontakt chybí', function () {
    $phone = (string) CompanyContext::run($this->company->id, fn () => DB::table('person_identifiers')->where('person_id', $this->customer)->where('type', 'phone')->value('value_normalized'));
    CompanyActions::run($this->company, new RunStatement('update room_messages set sender_identifier_id = null where room_id = ?', [$this->room]));
    CompanyActions::run($this->company, new RunStatement('delete from person_identifiers where person_id = ?', [$this->customer]));
    $proposal = ($this->card)();
    People::run($this->company, new AddPersonIdentifier($this->customer, 'phone', $phone));

    CreditNotes::approveCard($this->company, $proposal);

    expect(Proposals::load($this->company, $proposal)->payload['command']['input']['preview']['unsent'])->toBe('no_contact')
        ->and(DocumentDrafts::load($this->company, $this->credit)->state)->toBe(Document::ISSUED)
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe(CREDIT_SEND_ISSUED.' Zákazníkovi neodešel: když karta vznikla, nebylo kudy mu ho poslat. Teď už mu psát jde.');
});

it('zákazník bez místnosti jen se zapsaným číslem: souhlas mu založí místnost a dobropis odejde SMS (#1921)', function () {
    // Místnost karty člověku nepatří: zákazník zůstane jen se zapsaným číslem, bez místnosti (jako `InvoiceToRecordedContactTest`).
    CompanyActions::run($this->company, new RunStatement('update rooms set person_id = null where id = ?', [$this->room]));
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal);
    [$message] = InvoiceMessages::sent($this->company);
    $room = CompanyContext::run($this->company->id, fn () => RoomCustomer::roomIdOfPerson($this->customer));

    expect(Proposals::load($this->company, $proposal)->payload['command']['input']['channel'])->toBe('sms')
        ->and($room)->not->toBeNull()->not->toBe($this->room)
        ->and([$message->room_id, $message->channel, $message->reply_to_id, $message->template])->toBe([$room, 'sms', null, CreditNoteIssuedTemplate::NAME])
        ->and(InvoiceMessages::portalLinks($this->company))->toBe(1)
        ->and(($this->spoken)($proposal))->toBe(CREDIT_SEND_ISSUED.' Odkaz na něj odchází zákazníkovi SMS.');
});

it('dobropis k faktuře bez zakázky: zpráva nese odkaz na člověka, který dobropis ukazuje (#1904)', function () {
    PersonDocuments::move($this->company, $this->invoice, $this->customer);
    PersonDocuments::move($this->company, $this->credit, $this->customer);
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal);
    [$message] = InvoiceMessages::sent($this->company);
    $link = ($this->link)($message);

    expect([$message->channel, $message->template])->toBe(['sms', CreditNoteIssuedTemplate::NAME])
        ->and([$link?->job_id, $link?->person_id])->toBe([null, $this->customer])
        ->and($link === null ? [] : CompanyContext::run($this->company->id, fn () => PortalDocuments::idsOf($link)))->toContain($this->credit)
        ->and(($this->spoken)($proposal))->toBe(CREDIT_SEND_ISSUED.' Odkaz na něj odchází zákazníkovi SMS.');
});

it('exekutor odpověď zpracuje znovu: druhou zprávu nezařadí ani nevydá druhý odkaz', function () {
    $proposal = ($this->card)();
    CreditNotes::approveCard($this->company, $proposal);

    InvoiceMessages::reexecute($this->company);

    expect([count(InvoiceMessages::sent($this->company)), InvoiceMessages::portalLinks($this->company)])->toBe([1, 1])
        ->and(($this->spoken)($proposal))->toBe(CREDIT_SEND_ISSUED.' Odkaz na něj odchází zákazníkovi SMS.');
});

it('podpis v noci dobropis vystaví hned a zpráva zákazníkovi počká na ráno', function () {
    Outbound::at('2026-12-01 23:00');
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal);
    [$message] = InvoiceMessages::sent($this->company);

    expect(DocumentDrafts::load($this->company, $this->credit)->state)->toBe(Document::ISSUED)
        ->and($message->held_until?->setTimezone('Europe/Prague')->format('Y-m-d H:i'))->toBe('2026-12-02 08:00')
        ->and(($this->spoken)($proposal))->toEndWith(' Odkaz na něj odejde zákazníkovi SMS ve středu 2. prosince v 8:00.');
});
