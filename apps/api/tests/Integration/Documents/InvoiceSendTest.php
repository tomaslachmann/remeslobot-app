<?php

use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Actions\RevokePortalLink;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;
use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\Resend\ResendQuestion;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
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
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Proposals\SendAt;

/*
 * Odeslání vystavené faktury zákazníkovi (#277): týž souhlas s kartou „Vystavit a poslat“, který fakturu vystaví,
 * pošle zákazníkovi zprávu s odkazem do portálu. Pravidla karty a vystavení zkouší `InvoiceCardTest`. Exekutor návrhů
 * je konzument logu, proto se skutečným commitem; fronta odchozích zpráv skutečná, bez rozeslání jobem. Koncept:
 * neplátce, 2 ks baterie po 1 400 Kč; zákazník píše SMS.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | souhlas, zákazník má kanál | v téže transakci zpráva šablonou `invoice_issued` kanálem z karty, původ `tradesman`: částka a splatnost z dokladu, u převodu i VS, a odkaz do portálu zakázky pro jejího zákazníka; krok zprávy v deníku; věta souhlasu „Odkaz na ni odchází zákazníkovi SMS.“ |
 * | zákazník řekl „nepište mi“ před kartou | karta bez kanálu, text „… Zákazník řekl, ať mu nepíšeme, takže ji jen vystavím.“; faktura vystavená, zpráva ani odkaz nevznikne, věta souhlasu „Zákazníkovi neodešla: řekl, ať mu nepíšeme.“ |
 * | zákazník řekl „nepište mi“ až po kartě s kanálem | faktura vystavená, nic neodejde, táž věta souhlasu |
 * | faktura na zákazníka bez zakázky (#1907) | táž karta, zpráva i věta jako u zakázky; odkaz do portálu na člověka (bez zakázky) |
 * | faktura bez zakázky, zákazník řekl „nepište mi“ | jako u zakázky: karta i věta souhlasu to řeknou, nic neodejde |
 * | faktura bez zakázky, zákazník nemá kontakt | jako u zakázky: „… Zákazníkovi ji nemám kudy poslat.“, nic neodejde |
 * | druhá faktura bez zakázky témuž člověku | zpráva nese týž odkaz na člověka, nový nevznikne; po jeho odvolání vznikne nový (rozhodnutí orchestrátora 11. 12. 2026) |
 * | zákazník nemá kontakt (žádný kanál) | výchozí kanál `null`, text „… Zákazníkovi ji nemám kudy poslat.“; faktura vystavená, nic neodejde, věta „Zákazníkovi neodešla: nemá kontakt, kudy mu ji poslat.“ |
 * | kanál z karty mezitím přestal doručovat (kontakt zmizel) | faktura vystavená, zpráva ani odkaz nevznikne, věta „… kanálem z karty mu ji teď doručit nejde.“ |
 * | odeslání spadne na výjimce | faktura vystavená, návrh schválený (konzument se nezasekne), odkaz se nevydá, chyba v logu, věta „Zákazníkovi neodešla, poslat ji nešlo.“ |
 * | důvod se po odeslání změní (zákazník pak „nepište mi“ zruší) | věta souhlasu řekne důvod z doby odeslání |
 * | zpráva skončí ve stavu `unknown` | řemeslník dostane „Poslat znovu?“ (`resend`) jako u každé odchozí zprávy |
 * | PDF ještě není hotové (render selže) | zpráva s odkazem odejde i tak; PDF v portálu ukáže „připravuje se“ (#278) |
 * | exekutor odpověď zpracuje znovu | druhou zprávu nezařadí a druhý odkaz nevydá |
 * | každý kanál registru | má slovo pro větu o odeslání |
 * | podpis v pátek 19:30 | faktura vystavená, zpráva odejde hned, „Odkaz na ni odchází zákazníkovi SMS.“ |
 * | odklad v úterý 23:00 / v pátek 23:30 | faktura vystavená hned s datem vystavení dne podpisu; zpráva počká na začátek okna zpráv firmy (středa / pondělí 8:00); věta „Odkaz na ni odejde zákazníkovi SMS ve středu 2. prosince v 8:00.“ (zakladatel 9. 12. 2026) |
 * | podpis přesně ve 22:00:00, v noci změny času, u firmy v jiném pásmu | noc i ráno v čase firmy (review #1865 L5) |
 * | firma okno zpráv vypnula, podpis v noci | odklad není na co: karta nabízí jen „Poslat hned“ (#2550) |
 * | zpráva čekající na ráno se vrátí, stáhne nebo neodejde | věta řekne, že odkaz neodešel, ne „odchází“ (review #1865 S1) |
 * | zpráva čekající na ráno ráno odejde (`held_until` zůstane) | věta „Odkaz na ni odchází zákazníkovi SMS.“, ne „odejde … v …“ |
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    Proposals::registerTestModules();
    InvoiceMessages::realOutbound();
    // Exekutor návrhů si ověřovač podpisů vezme při prvním použití, proto falešný hned na začátku.
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    // Hodiny PHP i databáze: noc, ve které zpráva počká na ráno, se počítá z hodin databáze (#756 A5).
    Outbound::at('2026-11-26 10:00');
    $this->company = Companies::create('Hájek');
    $this->draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $this->room = CreditNotes::room($this->company, $this->draft);
    $this->customer = (string) CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', DocumentDrafts::load($this->company, $this->draft)->job_id)->value('customer_person_id'));
    $this->card = fn (?array $input = null): string => Proposals::approval($this->company, $this->room, ['type' => IssueInvoiceCommand::NAME, 'input' => $input ?? InvoiceMessages::cardInput($this->company, $this->draft)], text: null);
    $this->spoken = fn (string $proposal): ?string => CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($proposal)));
    $this->refuse = fn (bool $refused = true) => expect(CompanyActions::run($this->company, new SetContactRefusal($this->customer, $refused))->ok())->toBeTrue();
    // Zákazník bez telefonu: SMS mu doručit nejde a jiný kanál nemá.
    $this->uncontactable = function () {
        CompanyActions::run($this->company, new RunStatement('update room_messages set sender_identifier_id = null where room_id = ?', [$this->room]));
        CompanyActions::run($this->company, new RunStatement('delete from person_identifiers where person_id = ?', [$this->customer]));
    };
});

const INVOICE_SEND_ISSUED = 'Schváleno, je to hotové. Faktura 2026000001 (Jan Novák) je vystavená na 2 800 Kč se splatností 10. prosince.';

it('souhlas pošle zákazníkovi kanálem z karty odkaz do portálu s částkou a splatností z dokladu', function () {
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal);
    // Krok zprávy v deníku zapíše konzument z události zařazení, která vznikla až v běhu exekutoru.
    app(EventConsumers::class)->run();
    [$message] = InvoiceMessages::sent($this->company);
    // Adresu s tokenem skládá až odeslání z odkazu zprávy (dodatek ADR 0047, `MessageLinkTest`); tady jen, že otevře portál.
    $url = (string) app(PortalLinks::class)->messageUrl($this->company->id, (string) $message->link_ref, $this->room);
    $link = app(PortalLinks::class)->open(Str::afterLast($url, '/p/'));
    $job = DocumentDrafts::load($this->company, $this->draft)->job_id;

    // Zařazený text je jen šablona se zástupným místem odkazu; oznámení AI přidá převzetí k odeslání (ADR 0033).
    expect([$message->room_id, $message->channel, $message->initiated_by, $message->template, $message->link_kind])->toBe([$this->room, 'sms', InitiatedBy::Tradesman, InvoiceIssuedTemplate::NAME, PortalMessageLink::NAME])
        ->and($message->status)->toBe(OutboundStatus::Queued)
        ->and($message->body)->toBe('Posílám vám fakturu na 2 800 Kč se splatností 10. prosince. Fakturu i PDF najdete tady: [odkaz do portálu]')
        ->and([$link?->job_id, $link?->person_id])->toBe([$job, $this->customer])
        ->and(CompanyContext::run($this->company->id, fn () => AssistantStep::query()->where('result->message_id', $message->id)->exists()))->toBeTrue()
        ->and(($this->spoken)($proposal))->toBe(INVOICE_SEND_ISSUED.' Odkaz na ni odchází zákazníkovi SMS.');
});

it('faktura převodem: zpráva nese i variabilní symbol a QR platbu v portálu', function () {
    Issuing::bankAccount($this->company);

    CreditNotes::approveCard($this->company, ($this->card)(InvoiceMessages::cardInput($this->company, $this->draft, PaymentMethod::Cashless)));
    [$message] = InvoiceMessages::sent($this->company);

    expect($message->body)->toBe('Posílám vám fakturu na 2 800 Kč se splatností 10. prosince, variabilní symbol 2026000001. Fakturu, PDF i QR platbu najdete tady: [odkaz do portálu]');
});

it('zákazník řekl „nepište mi“ před kartou: karta kanál neslibuje, faktura se jen vystaví', function () {
    ($this->refuse)();
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);

    CreditNotes::approveCard($this->company, $proposal);

    expect($raised->payload['text'] ?? null)->toBe('Vystavit fakturu na 2 800 Kč (Jan Novák)? Zákazník řekl, ať mu nepíšeme, takže ji jen vystavím.')
        ->and([$raised->payload['command']['input']['channel'], $raised->payload['command']['input']['preview']['unsent']])->toBe([null, 'customer_refused'])
        ->and(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::ISSUED)
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe(INVOICE_SEND_ISSUED.' Zákazníkovi neodešla: řekl, ať mu nepíšeme.');
});

it('zákazník řekl „nepište mi“ až po kartě s kanálem: faktura se vystaví a nic neodejde', function () {
    $proposal = ($this->card)();
    ($this->refuse)();

    CreditNotes::approveCard($this->company, $proposal);

    expect(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::ISSUED)
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe(INVOICE_SEND_ISSUED.' Zákazníkovi neodešla: řekl, ať mu nepíšeme.');
});

it('faktura na zákazníka bez zakázky: souhlas pošle SMS s odkazem do portálu na něj jako u zakázky (#1907)', function () {
    CompanyActions::run($this->company, new RunStatement('update documents set job_id = null, person_id = ? where id = ?', [$this->customer, $this->draft]));
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal);
    [$message] = InvoiceMessages::sent($this->company);
    $url = (string) app(PortalLinks::class)->messageUrl($this->company->id, (string) $message->link_ref, $this->room);
    $link = app(PortalLinks::class)->open(Str::afterLast($url, '/p/'));

    expect(Proposals::load($this->company, $proposal)->payload['text'] ?? null)->toBe('Vystavit fakturu na 2 800 Kč (Jan Novák) a poslat ji zákazníkovi SMS?')
        ->and([$message->room_id, $message->channel, $message->template, $message->link_kind])->toBe([$this->room, 'sms', InvoiceIssuedTemplate::NAME, PortalMessageLink::NAME])
        ->and($message->body)->toBe('Posílám vám fakturu na 2 800 Kč se splatností 10. prosince. Fakturu i PDF najdete tady: [odkaz do portálu]')
        ->and([$link?->job_id, $link?->person_id])->toBe([null, $this->customer])
        ->and(($this->spoken)($proposal))->toBe(INVOICE_SEND_ISSUED.' Odkaz na ni odchází zákazníkovi SMS.');
});

it('faktura na zákazníka bez zakázky, který řekl „nepište mi“: karta i věta souhlasu to řeknou, nic neodejde (#1907)', function () {
    CompanyActions::run($this->company, new RunStatement('update documents set job_id = null, person_id = ? where id = ?', [$this->customer, $this->draft]));
    ($this->refuse)();
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);

    CreditNotes::approveCard($this->company, $proposal);

    expect($raised->payload['text'] ?? null)->toBe('Vystavit fakturu na 2 800 Kč (Jan Novák)? Zákazník řekl, ať mu nepíšeme, takže ji jen vystavím.')
        ->and($raised->payload['command']['input']['preview']['unsent'])->toBe('customer_refused')
        ->and([DocumentDrafts::load($this->company, $this->draft)->state, InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([Document::ISSUED, [], 0])
        ->and(($this->spoken)($proposal))->toBe(INVOICE_SEND_ISSUED.' Zákazníkovi neodešla: řekl, ať mu nepíšeme.');
});

it('faktura na zákazníka bez zakázky, který nemá kontakt: karta i věta souhlasu to řeknou, nic neodejde (#1907)', function () {
    CompanyActions::run($this->company, new RunStatement('update documents set job_id = null, person_id = ? where id = ?', [$this->customer, $this->draft]));
    ($this->uncontactable)();
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);

    CreditNotes::approveCard($this->company, $proposal);

    expect($raised->payload['text'] ?? null)->toBe('Vystavit fakturu na 2 800 Kč (Jan Novák)? Zákazníkovi ji nemám kudy poslat.')
        ->and($raised->payload['command']['input']['preview']['unsent'])->toBe('no_contact')
        ->and([DocumentDrafts::load($this->company, $this->draft)->state, InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([Document::ISSUED, [], 0])
        ->and(($this->spoken)($proposal))->toBe(INVOICE_SEND_ISSUED.' Zákazníkovi neodešla: nemá kontakt, kudy mu ji poslat.');
});

it('další faktura bez zakázky témuž zákazníkovi nese týž odkaz na něj; po odvolání vznikne nový', function () {
    $drafts = [$this->draft, Issuing::draft($this->company, [Issuing::freeRow()]), Issuing::draft($this->company, [Issuing::freeRow()])];
    $send = function (string $draft) {
        CompanyActions::run($this->company, new RunStatement('update documents set job_id = null, person_id = ? where id = ?', [$this->customer, $draft]));
        CreditNotes::approveCard($this->company, ($this->card)(InvoiceMessages::cardInput($this->company, $draft)));
    };
    $send($drafts[0]);
    $send($drafts[1]);
    [$first, $second] = InvoiceMessages::sent($this->company);
    $shared = [$second->link_ref, InvoiceMessages::portalLinks($this->company)];

    $revoked = CompanyActions::run($this->company, new RevokePortalLink((string) $first->link_ref))->ok();
    $send($drafts[2]);
    $third = InvoiceMessages::sent($this->company)[2];

    expect($first->link_ref)->not->toBeNull()
        ->and($shared)->toBe([$first->link_ref, 1])
        ->and($revoked)->toBeTrue()
        ->and($third->link_ref)->not->toBe($first->link_ref)
        ->and(InvoiceMessages::portalLinks($this->company))->toBe(2)
        ->and(app(PortalLinks::class)->messageUrl($this->company->id, (string) $third->link_ref, $this->room))->not->toBeNull();
});

it('věta souhlasu řekne důvod z doby odeslání, ne dnešní stav zákazníka', function () {
    ($this->refuse)();
    $proposal = ($this->card)();
    CreditNotes::approveCard($this->company, $proposal);

    ($this->refuse)(false);

    expect(($this->spoken)($proposal))->toBe(INVOICE_SEND_ISSUED.' Zákazníkovi neodešla: řekl, ať mu nepíšeme.');
});

it('zákazník bez kontaktu: karta bez kanálu řekne, že fakturu nemá kudy poslat; souhlas ji jen vystaví', function () {
    ($this->uncontactable)();
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);

    CreditNotes::approveCard($this->company, $proposal);

    expect($raised->payload['text'] ?? null)->toBe('Vystavit fakturu na 2 800 Kč (Jan Novák)? Zákazníkovi ji nemám kudy poslat.')
        ->and([$raised->payload['command']['input']['channel'], $raised->payload['command']['input']['preview']['unsent']])->toBe([null, 'no_contact'])
        ->and(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::ISSUED)
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe(INVOICE_SEND_ISSUED.' Zákazníkovi neodešla: nemá kontakt, kudy mu ji poslat.');
});

it('kanál z karty mezitím přestal doručovat: odkaz se nevydá a věta souhlasu to řekne', function () {
    $proposal = ($this->card)();
    ($this->uncontactable)();

    CreditNotes::approveCard($this->company, $proposal);

    expect(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::ISSUED)
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe(INVOICE_SEND_ISSUED.' Zákazníkovi neodešla: kanálem z karty mu ji teď doručit nejde.');
});

it('odeslání spadne na výjimce: faktura zůstane vystavená, návrh vyřízený, chyba v logu', function () {
    Exceptions::fake();
    $this->mock(OutboundMessages::class)->shouldReceive('send')->andThrow(new RuntimeException('fronta spadla'));
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal);

    Exceptions::assertReported(fn (RuntimeException $failure) => $failure->getMessage() === 'fronta spadla');
    expect(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::ISSUED)
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(InvoiceMessages::portalLinks($this->company))->toBe(0)
        ->and(($this->spoken)($proposal))->toBe(INVOICE_SEND_ISSUED.' Zákazníkovi neodešla, poslat ji nešlo.');
});

it('zpráva s fakturou ve stavu unknown: řemeslník dostane „Poslat znovu?“', function () {
    CreditNotes::approveCard($this->company, ($this->card)());
    [$message] = InvoiceMessages::sent($this->company);
    // Stav, ve kterém dispečer zprávu nechá, když ani dohledání neví, jestli došla; přechod zkouší testy dispečera.
    CompanyActions::run($this->company, new RunStatement("update room_messages set status = 'unknown' where id = ?", [$message->id]));

    $asked = CompanyContext::run($this->company->id, fn () => app(ResendQuestion::class)->ask(RoomMessage::query()->findOrFail($message->id), 1, null, null));

    expect($asked?->ok())->toBeTrue();
});

it('PDF faktury není hotové: zpráva s odkazem odejde i tak', function () {
    app(FakeRenderer::class)->fails = true;

    CreditNotes::approveCard($this->company, ($this->card)());

    expect(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::ISSUED)
        ->and(array_map(fn (RoomMessage $message) => $message->template, InvoiceMessages::sent($this->company)))->toBe([InvoiceIssuedTemplate::NAME]);
});

it('exekutor odpověď zpracuje znovu: druhou zprávu nezařadí ani nevydá druhý odkaz', function () {
    $proposal = ($this->card)();
    CreditNotes::approveCard($this->company, $proposal);

    InvoiceMessages::reexecute($this->company);

    expect([count(InvoiceMessages::sent($this->company)), InvoiceMessages::portalLinks($this->company)])->toBe([1, 1])
        ->and(($this->spoken)($proposal))->toBe(INVOICE_SEND_ISSUED.' Odkaz na ni odchází zákazníkovi SMS.');
});

it('každý kanál registru má slovo pro větu o odeslání', function () {
    $words = array_map(fn (Channel $channel) => $channel->viaWords(), app(Channels::class)->all());

    expect($words)->not->toContain('')->and(app(Channels::class)->get('storefront')->viaWords())->toBe('do výlohy');
});

it('Č7: podpis fakturu vystaví hned, zpráva odejde podle tlačítka: hned, nebo na začátku doby zpráv', function (bool $later, string $at, string $issued, ?string $heldUntil, string $sentence, string $timezone = 'Europe/Prague') {
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->company->id)->update(['timezone' => $timezone]);
    Outbound::at($at);
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal, later: $later);
    [$message] = InvoiceMessages::sent($this->company);
    $invoice = DocumentDrafts::load($this->company, $this->draft);

    expect([$invoice->state, $invoice->issue_date])->toBe([Document::ISSUED, $issued])
        ->and($message->held_until?->setTimezone('Europe/Prague')->format('Y-m-d H:i'))->toBe($heldUntil)
        ->and(($this->spoken)($proposal))->toEndWith($sentence);
})->with([
    'pátek 19:30 hned' => [false, '2026-11-27 19:30', '2026-11-27', null, ' Odkaz na ni odchází zákazníkovi SMS.'],
    'úterý 23:00, druhé tlačítko' => [false, '2026-12-01 23:00', '2026-12-01', null, ' Odkaz na ni odchází zákazníkovi SMS.'],
    'úterý 19:30 odklad (Č3)' => [true, '2026-12-01 19:30', '2026-12-01', '2026-12-02 08:00', ' Odkaz na ni odejde zákazníkovi SMS ve středu 2. prosince v 8:00.'],
    'úterý 23:00' => [true, '2026-12-01 23:00', '2026-12-01', '2026-12-02 08:00', ' Odkaz na ni odejde zákazníkovi SMS ve středu 2. prosince v 8:00.'],
    'pátek 23:30' => [true, '2026-11-27 23:30', '2026-11-27', '2026-11-30 08:00', ' Odkaz na ni odejde zákazníkovi SMS v pondělí 30. listopadu v 8:00.'],
    // Hranice zdi: 22:00:00 už je noc (review #1865 L5).
    'úterý 22:00:00' => [true, '2026-12-01 22:00:00', '2026-12-01', '2026-12-02 08:00', ' Odkaz na ni odejde zákazníkovi SMS ve středu 2. prosince v 8:00.'],
    // Noc přechodu na zimní čas (25. 10. 2026 ve 3:00): ráno je 8:00 zimního času, ne o hodinu vedle.
    'sobota 24. 10. 23:30 přes změnu času' => [true, '2026-10-24 23:30', '2026-10-24', '2026-10-26 08:00', ' Odkaz na ni odejde zákazníkovi SMS v pondělí 26. října v 8:00.'],
    // Firma v Londýně: noc i ráno v jejím čase. Ve 23:30 pražského času je u ní 22:30, zpráva počká do 8:00 londýnského (9:00 pražského).
    'firma v Londýně, 23:30 pražského času' => [true, '2026-12-01 23:30', '2026-12-01', '2026-12-02 09:00', ' Odkaz na ni odejde zákazníkovi SMS ve středu 2. prosince v 8:00.', 'Europe/London'],
]);

it('zpráva s fakturou, která čeká na ráno, se mezitím vrátí nebo stáhne: věta neříká, že odkaz odchází', function (Closure $drop, string $sentence) {
    Outbound::at('2026-12-01 23:00');
    $proposal = ($this->card)();
    CreditNotes::approveCard($this->company, $proposal, later: true);
    [$message] = InvoiceMessages::sent($this->company);

    $drop($this->company, $message->id);

    expect(($this->spoken)($proposal))->toStartWith('Schváleno, je to hotové. Faktura 2026000001')->toEndWith($sentence)
        ->not->toContain('odchází')->not->toContain('odejde');
})->with([
    'řemeslník ji v noci vrátí' => [fn (Company $company, string $id) => expect(Outbound::undo($company, $id)->ok())->toBeTrue(), ' Odkaz na ni zákazníkovi neodešel: zpráva byla před odesláním vrácena.'],
    'ráno ji dispečer stáhne' => [fn (Company $company, string $id) => CompanyActions::run($company, new RunStatement("update room_messages set status = 'withdrawn', status_reason = 'silent' where id = ?", [$id])), ' Odkaz na ni zákazníkovi neodešel: zpráva byla před odesláním stažena.'],
    'odeslání selže' => [fn (Company $company, string $id) => CompanyActions::run($company, new RunStatement("update room_messages set status = 'failed', status_reason = 'rejected' where id = ?", [$id])), ' Zákazníkovi neodešla, poslat ji nešlo.'],
]);

it('zpráva s fakturou, která čekala na ráno, ráno odejde: věta řekne, že odkaz odchází, ne kdy odejde', function () {
    Outbound::at('2026-12-01 23:00');
    $proposal = ($this->card)();
    CreditNotes::approveCard($this->company, $proposal, later: true);
    [$message] = InvoiceMessages::sent($this->company);

    CompanyActions::run($this->company, new RunStatement("update room_messages set status = 'sent' where id = ?", [$message->id]));

    expect($message->held_until)->not->toBeNull()
        ->and(($this->spoken)($proposal))->toEndWith(' Odkaz na ni odchází zákazníkovi SMS.');
});

it('odklad, který už neplatí, odmítne server celý: nevystaví se ani faktura (doba zpráv se mezitím změnila)', function () {
    Outbound::at('2026-12-01 20:59');
    $proposal = ($this->card)();
    $button = SendAt::later($this->company, $proposal);
    expect(Outbound::window($this->company, array_fill_keys([1, 2, 3, 4, 5], [['09:00', '18:00']]))->ok())->toBeTrue();
    Outbound::at('2026-12-01 21:01');

    $answered = Proposals::answer($this->company, Proposals::tradesman($this->company), $proposal, $button, new DeviceSignature(Proposals::load($this->company, $proposal)->payload_hash, Issuing::SIGNED));
    app(EventConsumers::class)->run();

    expect($answered->data['code'] ?? null)->toBe('send_time_changed')
        ->and(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::DRAFT)
        ->and(InvoiceMessages::sent($this->company))->toBe([]);
});

it('smazaný koncept výpis karet neshodí: karta jen nenabízí čas odeslání', function () {
    Outbound::at('2026-12-01 23:00');
    $card = Proposals::load($this->company, ($this->card)());
    $card->payload = array_replace_recursive($card->payload, ['command' => ['input' => ['document_id' => (string) Str::uuid7()]]]);

    $offer = CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->answerOptions($card));

    expect($offer->choices)->toBe([['decision' => 'approve'], ['decision' => 'decline']])
        ->and($offer->sendTime)->toBeNull();
});

it('firma dobu zpráv vypnula: odklad není, zpráva s fakturou podepsanou v noci odejde hned', function () {
    expect(Outbound::window($this->company, [])->ok())->toBeTrue();
    Outbound::at('2026-12-01 23:00');
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal);
    [$message] = InvoiceMessages::sent($this->company);

    expect($message->held_until)->toBeNull()
        ->and(($this->spoken)($proposal))->toEndWith(' Odkaz na ni odchází zákazníkovi SMS.');
});
