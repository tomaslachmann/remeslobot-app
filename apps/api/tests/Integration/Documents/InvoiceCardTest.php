<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;
use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceCardInput;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\Resend\ResendQuestion;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\DraftRevisions;
use Tests\Support\Documents\Issuing;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Karta „Vystavit a poslat“ (#1160, #277): koncept faktury se vystaví až po souhlasu řemeslníka s podpisem zařízení
 * a týž souhlas pošle zákazníkovi zprávu s odkazem do portálu. Exekutor návrhů je konzument logu, proto se skutečným
 * commitem. Koncept: neplátce, 2 ks baterie po 1 400 Kč; zákazník píše SMS.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | koncept s řádky, založí se karta | schválení s `requires_signature`, text „Vystavit fakturu na 2 800 Kč (Jan Novák) a poslat ji zákazníkovi SMS?“, vstup nese položky, celého odběratele, k úhradě, lhůtu, způsob platby, kanál `sms`, prázdné `blockers` a upozornění na chybějící zápis v rejstříku; nic se nevystaví ani neodejde |
 * | souhlas s podpisem | faktura vystavená; podpis ověřen nad zprávou souhlasu; věta souhlasu s číslem, částkou, splatností a „Odkaz na ni odešel zákazníkovi SMS.“ (bez upozornění na rejstřík) |
 * | souhlas, zákazník má kanál (#277) | v téže transakci zpráva šablonou `invoice_issued` kanálem z karty, původ `tradesman`: částka a splatnost z dokladu, u převodu i VS, a odkaz do portálu zakázky pro jejího zákazníka; krok zprávy v deníku |
 * | zákazník řekl „nepište mi“ (#277) | faktura vystavená, zpráva ani odkaz nevznikne, věta souhlasu „Zákazníkovi neodešla: řekl, ať mu nepíšeme.“ |
 * | karta bez kanálu, zákazník nemá kudy psát (#277) | text karty „… Zákazníkovi ji nemám kudy poslat.“; faktura vystavená, nic neodejde, věta souhlasu „Zákazníkovi neodešla: nemá kontakt, kudy mu ji poslat.“ |
 * | zpráva skončí ve stavu `unknown` (#277) | řemeslník dostane „Poslat znovu?“ (`resend`) jako u každé odchozí zprávy |
 * | PDF ještě není hotové (render selže) (#277) | zpráva s odkazem odejde i tak; PDF v portálu ukáže „připravuje se“ (#278) |
 * | opakované provedení (#277) | druhou zprávu nezařadí a druhý odkaz nevydá |
 * | firma má zápis v rejstříku | karta bez upozornění |
 * | jiný než výchozí účet firmy | vystaví se na zvolený účet |
 * | koncept se mezitím změnil | nic se nevystaví, návrh failed, „Schváleno, ale nešlo to: mezitím se to změnilo.“ |
 * | odběratel se změnil mezi kartou a souhlasem (fakturační název, IČO, adresa, sloučení lidí) | nic se nevystaví, `preview_changed` |
 * | karta bezhotovostně bez účtu firmy (`preview_digest: null`), firma pak účet přidá | nic se nevystaví, `preview_changed` |
 * | zákazník bez jména / bez účtu firmy bezhotovostně / odhad sazby | karta vznikne s důvodem v `blockers`; souhlas nic nevystaví, návrh failed s týmž důvodem ve větě souhlasu, koncept zůstane |
 * | firma mezitím nemá výchozí účet, bezhotovostní platba | nic se nevystaví, důvod `bank_account_required` ve větě souhlasu |
 * | řemeslník kartu odmítne, souhlas bez podpisu, stažená karta | nic se nevystaví |
 * | neplatný vstup, ID není UUID, cizí koncept, jiná verze, jiná částka, jiný náhled, vystavená faktura, koncept dobropisu, cizí zákazník, neznámý kanál | karta nevznikne s kódem |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    // Exekutor návrhů si ověřovač podpisů vezme při prvním použití, proto falešný hned na začátku.
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    AcceptSignatures::$messages = [];
    $this->travelTo(CarbonImmutable::parse('2026-11-26 10:00', 'Europe/Prague'));
    $this->company = Companies::create('Hájek');
    $this->draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $this->room = CreditNotes::room($this->company, $this->draft);
    $this->input = fn (PaymentMethod $method = PaymentMethod::Cash): array => invoiceCardInput($this->company, $this->draft, $method);
    $this->card = fn (?array $input = null): string => Proposals::approval($this->company, $this->room, ['type' => IssueInvoiceCommand::NAME, 'input' => $input ?? ($this->input)()], text: null);
    $this->spoken = fn (string $proposal): ?string => CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($proposal)));
});

/**
 * Vstup karty nad konceptem `$draft`, jak ho skládá založení karty, s výchozím kanálem zákazníka.
 *
 * @return array<string, mixed>
 */
function invoiceCardInput(Company $company, string $draft, PaymentMethod $method = PaymentMethod::Cash): array
{
    return CompanyContext::run($company->id, function () use ($draft, $method) {
        $document = Document::query()->findOrFail($draft);

        return InvoiceCardInput::of($document, $method, channel: InvoiceCardInput::defaultChannel($document));
    });
}

/**
 * Odchozí zprávy firmy zákazníkům v pořadí vzniku.
 *
 * @return list<RoomMessage>
 */
function invoiceIssuedMessages(Company $company): array
{
    return CompanyContext::run($company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->orderBy('created_at')->orderBy('id')->get()->all());
}

/** Skutečná fronta odchozích zpráv místo záznamu z `Proposals::registerTestModules()`, bez rozeslání jobem. */
function invoiceRealOutbound(): void
{
    Queue::fake();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
}

/** Počet odkazů do portálu, které firma vydala. */
function invoicePortalLinks(Company $company): int
{
    return CompanyContext::run($company->id, fn () => DB::table('portal_links')->count());
}

it('karta nese položky, odběratele, k úhradě, lhůtu, způsob platby, kanál a upozornění; do souhlasu nic nevystaví', function () {
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);
    $input = $raised->payload['command']['input'];

    expect($raised->requires_signature)->toBeTrue()
        ->and($raised->payload['text'] ?? null)->toBe('Vystavit fakturu na 2 800 Kč (Jan Novák) a poslat ji zákazníkovi SMS?')
        ->and([$input['payable'], $input['payment_method'], $input['due_days'], $input['channel'], $input['preview']['buyer']['name'], $input['preview']['blockers']])->toBe([280000, 'cash', PaymentTerms::DEFAULT_DUE_DAYS, 'sms', 'Jan Novák', []])
        ->and(array_column($input['preview']['warnings'], 'code'))->toBe(['registry_entry_missing'])
        ->and($input['preview']['lines'])->toEqual([['name' => 'baterie', 'quantity' => '2.000', 'unit' => 'piece', 'unit_price' => 140000, 'vat_code' => null, 'vat_rate_bp' => 0, 'vat_estimated' => false, 'total' => 280000]])
        ->and($input['preview_digest'])->toBe(Issuing::preview($this->company, $this->draft)->digest())
        ->and(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::DRAFT)
        ->and(invoiceIssuedMessages($this->company))->toBe([]);
});

it('souhlas s podpisem fakturu vystaví; věta souhlasu řekne číslo, částku, splatnost a kudy odkaz odešel', function () {
    $company = $this->company;
    $proposal = ($this->card)();
    $raised = Proposals::load($company, $proposal);

    CreditNotes::approveCard($company, $proposal);
    $document = DocumentDrafts::load($company, $this->draft);

    expect([$document->state, $document->totals['payable'] ?? null, $document->payment_method, $document->due_date])->toBe([Document::ISSUED, 280000, 'cash', '2026-12-10'])
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, je to hotové. Faktura 2026000001 (Jan Novák) je vystavená na 2 800 Kč se splatností 10. prosince. Odkaz na ni odešel zákazníkovi SMS.')
        // Souhlas i vystavení ověří podpis nad touž zprávou souhlasu, ne nad obsahem akce.
        ->and(AcceptSignatures::$messages)->toBe(array_fill(0, 2, ProposalSignature::message($company->id, $proposal, $raised->payload_hash, ['decision' => 'approve'])));
});

it('souhlas pošle zákazníkovi kanálem z karty odkaz do portálu s částkou a splatností z dokladu', function () {
    invoiceRealOutbound();
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal);
    // Krok zprávy v deníku zapíše konzument z události zařazení, která vznikla až v běhu exekutoru.
    app(EventConsumers::class)->run();
    [$message] = invoiceIssuedMessages($this->company);
    $token = Str::afterLast($message->body, '/p/');
    $link = app(PortalLinks::class)->open($token);
    $job = DocumentDrafts::load($this->company, $this->draft)->job_id;

    // Zařazený text je jen šablona; oznámení AI přidá převzetí k odeslání (ADR 0033). Částka a splatnost jsou z dokladu.
    expect([$message->room_id, $message->channel, $message->initiated_by, $message->template])->toBe([$this->room, 'sms', InitiatedBy::Tradesman, InvoiceIssuedTemplate::NAME])
        ->and($message->status)->toBe(OutboundStatus::Queued)
        ->and($message->body)->toBe('Posílám vám fakturu na 2 800 Kč se splatností 10. prosince. Fakturu i PDF najdete tady: '.route('portal.show', ['token' => $token]))
        ->and([$link?->job_id, $link?->person_id])->toBe([$job, CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', $job)->value('customer_person_id'))])
        ->and(CompanyContext::run($this->company->id, fn () => AssistantStep::query()->where('result->message_id', $message->id)->exists()))->toBeTrue();
});

it('faktura převodem: zpráva nese i variabilní symbol a QR platbu v portálu', function () {
    invoiceRealOutbound();
    Issuing::bankAccount($this->company);

    CreditNotes::approveCard($this->company, ($this->card)(($this->input)(PaymentMethod::Cashless)));
    [$message] = invoiceIssuedMessages($this->company);

    expect($message->body)->toBe('Posílám vám fakturu na 2 800 Kč se splatností 10. prosince, variabilní symbol 2026000001. Fakturu, PDF i QR platbu najdete tady: '.route('portal.show', ['token' => Str::afterLast($message->body, '/p/')]));
});

it('zákazník řekl „nepište mi“: faktura je vystavená, nic neodejde a věta souhlasu to řekne', function () {
    invoiceRealOutbound();
    $person = (string) CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', DocumentDrafts::load($this->company, $this->draft)->job_id)->value('customer_person_id'));
    expect(CompanyActions::run($this->company, new SetContactRefusal($person, true))->ok())->toBeTrue();
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal);

    expect(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::ISSUED)
        ->and([invoiceIssuedMessages($this->company), invoicePortalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe('Schváleno, je to hotové. Faktura 2026000001 (Jan Novák) je vystavená na 2 800 Kč se splatností 10. prosince. Zákazníkovi neodešla: řekl, ať mu nepíšeme.');
});

it('karta bez kanálu: řekne, že fakturu nemá kudy poslat; souhlas ji jen vystaví', function () {
    invoiceRealOutbound();
    $proposal = ($this->card)([...($this->input)(), 'channel' => null]);

    CreditNotes::approveCard($this->company, $proposal);

    expect(Proposals::load($this->company, $proposal)->payload['text'] ?? null)->toBe('Vystavit fakturu na 2 800 Kč (Jan Novák)? Zákazníkovi ji nemám kudy poslat.')
        ->and(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::ISSUED)
        ->and([invoiceIssuedMessages($this->company), invoicePortalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe('Schváleno, je to hotové. Faktura 2026000001 (Jan Novák) je vystavená na 2 800 Kč se splatností 10. prosince. Zákazníkovi neodešla: nemá kontakt, kudy mu ji poslat.');
});

it('zpráva s fakturou ve stavu unknown: řemeslník dostane „Poslat znovu?“', function () {
    invoiceRealOutbound();
    CreditNotes::approveCard($this->company, ($this->card)());
    [$message] = invoiceIssuedMessages($this->company);
    // Stav, ve kterém dispečer zprávu nechá, když ani dohledání neví, jestli došla; přechod zkouší testy dispečera.
    CompanyActions::run($this->company, new RunStatement("update room_messages set status = 'unknown' where id = ?", [$message->id]));

    $asked = CompanyContext::run($this->company->id, fn () => app(ResendQuestion::class)->ask(RoomMessage::query()->findOrFail($message->id), 1, null, null));

    expect($asked?->ok())->toBeTrue();
});

it('PDF faktury není hotové: zpráva s odkazem odejde i tak', function () {
    invoiceRealOutbound();
    app(FakeRenderer::class)->fails = true;

    CreditNotes::approveCard($this->company, ($this->card)());

    expect(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::ISSUED)
        ->and(array_map(fn (RoomMessage $message) => $message->template, invoiceIssuedMessages($this->company)))->toBe([InvoiceIssuedTemplate::NAME]);
});

it('opakované provedení druhou zprávu nezařadí ani nevydá druhý odkaz', function () {
    invoiceRealOutbound();
    CreditNotes::approveCard($this->company, ($this->card)());
    $job = DocumentDrafts::load($this->company, $this->draft)->job_id;

    $again = app(PortalMessages::class)->send(Actor::tradesman($this->company->id, Proposals::tradesman($this->company)), $job, InvoiceIssuedTemplate::NAME, "invoice:{$this->draft}:issued_message", 'sms');

    expect([$again, count(invoiceIssuedMessages($this->company)), invoicePortalLinks($this->company)])->toBe([null, 1, 1]);
});

it('každý kanál registru má slovo pro větu o odeslání', function () {
    $words = array_map(fn (Channel $channel) => PortalMessages::via($channel->name()), app(Channels::class)->all());

    expect($words)->not->toContain('')->and(PortalMessages::via('storefront'))->toBe('do výlohy');
});

it('firma se zápisem v rejstříku: karta bez upozornění', function () {
    CompanyActions::run($this->company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$this->company->id]));

    expect(Proposals::load($this->company, ($this->card)())->payload['command']['input']['preview']['warnings'])->toBe([]);
});

it('karta s jiným než výchozím účtem firmy vystaví fakturu na ten účet', function () {
    Issuing::bankAccount($this->company);
    $other = Issuing::bankAccount($this->company, Issuing::OTHER_IBAN, default: false);
    $input = CompanyContext::run($this->company->id, fn () => InvoiceCardInput::of(Document::query()->findOrFail($this->draft), PaymentMethod::Cashless, bankAccountId: $other, channel: 'sms'));
    $proposal = ($this->card)($input);

    CreditNotes::approveCard($this->company, $proposal);
    $document = DocumentDrafts::load($this->company, $this->draft);

    expect([$document->state, $document->supplier_snapshot['bank_account']['iban'] ?? null])->toBe([Document::ISSUED, Issuing::OTHER_IBAN]);
});

it('koncept změněný mezi kartou a souhlasem: nic se nevystaví a starý souhlas skončí konfliktem verze', function () {
    $proposal = ($this->card)();
    Issuing::draft($this->company, [Issuing::freeRow(150000)], $this->draft);

    CreditNotes::approveCard($this->company, $proposal);

    expect(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::DRAFT)
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, ale nešlo to: mezitím se to změnilo.');
});

it('odběratel změněný mezi kartou a souhlasem: faktura se na jiného odběratele nevystaví', function (string $statement) {
    $proposal = ($this->card)();
    CompanyActions::run($this->company, new RunStatement($statement, [DocumentDrafts::load($this->company, $this->draft)->job_id]));

    CreditNotes::approveCard($this->company, $proposal);

    expect(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::DRAFT)
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, ale nešlo to: Náhled dokladu se mezitím změnil. Podívej se na něj znovu.');
})->with([
    'fakturační název' => ["update persons set billing_name = 'Novák stavby s.r.o.' where id = (select customer_person_id from jobs where id = ?)"],
    'IČO' => ["update persons set ico = '27074358' where id = (select customer_person_id from jobs where id = ?)"],
    'adresa' => ["update persons set billing_street = 'Dlouhá', billing_building_number = '12', billing_city = 'Praha', billing_postal_code = '11000', billing_country = 'CZ' where id = (select customer_person_id from jobs where id = ?)"],
    // Sloučení lidí: zakázka teď patří jinému člověku se stejným jménem i údaji, liší se jen `person_id`.
    'sloučení lidí' => [<<<'SQL'
        with job as (select customer_person_id as person_id from jobs where id = ?),
        copy as (
            insert into persons select (jsonb_populate_record(null::persons, to_jsonb(p) || jsonb_build_object('id', gen_random_uuid()))).*
            from persons p join job on p.id = job.person_id returning id
        )
        update jobs set customer_person_id = (select id from copy) where customer_person_id = (select person_id from job)
        SQL],
]);

it('karta bezhotovostní faktury z doby bez účtu firmy: firma pak účet přidá a souhlas se starou kartou nic nevystaví', function () {
    $proposal = ($this->card)(($this->input)(PaymentMethod::Cashless));
    $input = Proposals::load($this->company, $proposal)->payload['command']['input'];
    Issuing::bankAccount($this->company);

    CreditNotes::approveCard($this->company, $proposal);

    expect([$input['preview_digest'], $input['preview']['bank_account']])->toBe([null, null])
        ->and(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::DRAFT)
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, ale nešlo to: Náhled dokladu se mezitím změnil. Podívej se na něj znovu.');
});

it('karta s důvodem, který brání vystavení: vznikne s ním; souhlas nic nevystaví a koncept zůstane', function (Closure $before, PaymentMethod $method, string $code, string $reason) {
    $company = $this->company;
    $before($company, $this->draft);
    $proposal = ($this->card)(invoiceCardInput($company, $this->draft, $method));
    $blockers = Proposals::load($company, $proposal)->payload['command']['input']['preview']['blockers'];

    CreditNotes::approveCard($company, $proposal);

    expect($blockers)->toBe([['code' => $code, 'reason' => $reason]])
        ->and(DocumentDrafts::load($company, $this->draft)->state)->toBe(Document::DRAFT)
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->spoken)($proposal))->toBe("Schváleno, ale nešlo to: {$reason}");
})->with([
    'zákazník bez jména' => [
        fn (Company $company, string $draft) => CompanyActions::run($company, new RunStatement('update persons set display_name = null, short_name = null where id = (select customer_person_id from jobs where id = ?)', [DocumentDrafts::load($company, $draft)->job_id])),
        PaymentMethod::Cash,
        'buyer_name_missing',
        'Doklad nejde vystavit: zákazník zakázky nemá jméno.',
    ],
    'firma bez účtu, bezhotovostně' => [
        fn () => null,
        PaymentMethod::Cashless,
        'bank_account_required',
        'Bezhotovostní doklad potřebuje bankovní účet firmy. Přidej účet, nebo vystav doklad v hotovosti.',
    ],
    'řádek s odhadem sazby DPH' => [
        function (Company $company, string $draft) {
            DraftRevisions::payer($company);
            Issuing::draft($company, [Issuing::freeRow(vatCode: 'standard', estimated: true)], $draft);
        },
        PaymentMethod::Cash,
        'document_incomplete',
        'Doklad nejde vystavit, dokud u každého řádku není jasná sazba DPH.',
    ],
]);

it('karta nad zákazníkem bez jména má text bez jména', function () {
    CompanyActions::run($this->company, new RunStatement('update persons set display_name = null, short_name = null where id = (select customer_person_id from jobs where id = ?)', [DocumentDrafts::load($this->company, $this->draft)->job_id]));

    expect(Proposals::load($this->company, ($this->card)())->payload['text'] ?? null)->toBe('Vystavit fakturu na 2 800 Kč (zákazník bez jména) a poslat ji zákazníkovi SMS?');
});

it('firma mezitím nemá výchozí účet: souhlas nic nevystaví a důvod je ve větě souhlasu', function () {
    Issuing::bankAccount($this->company);
    $proposal = ($this->card)(($this->input)(PaymentMethod::Cashless));
    CompanyActions::run($this->company, new RunStatement('update company_bank_accounts set is_default = false where company_id = ?', [$this->company->id]));

    CreditNotes::approveCard($this->company, $proposal);

    expect(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::DRAFT)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, ale nešlo to: Bezhotovostní doklad potřebuje bankovní účet firmy. Přidej účet, nebo vystav doklad v hotovosti.');
});

it('karta s odhadem sazby ukáže příznak odhadu u řádku', function () {
    DraftRevisions::payer($this->company);
    Issuing::draft($this->company, [Issuing::freeRow(vatCode: 'standard'), Issuing::freeRow(vatCode: 'standard', estimated: true)], $this->draft);

    $input = Proposals::load($this->company, ($this->card)())->payload['command']['input'];

    expect(array_column($input['preview']['lines'], 'vat_estimated'))->toBe([false, true]);
});

it('odmítnutá karta ani souhlas bez podpisu fakturu nevystaví', function (string $decision, ?string $signature) {
    $company = $this->company;
    $proposal = ($this->card)();

    if ($decision === 'approve') {
        CreditNotes::approveCard($company, $proposal, $signature);
    } else {
        Proposals::answer($company, Proposals::tradesman($company), $proposal, ['decision' => 'decline']);
        app(EventConsumers::class)->run();
    }

    expect(DocumentDrafts::load($company, $this->draft)->state)->toBe(Document::DRAFT);
})->with(['odmítnutí' => ['decline', null], 'bez podpisu' => ['approve', null], 'neplatný podpis' => ['approve', 'forged']]);

it('stažená karta po souhlasu nic nevystaví', function () {
    $company = $this->company;
    $proposal = ($this->card)();
    $withdrawn = app(DomainProposals::class)->withdraw(Actor::assistantFor($company->id, Proposals::tradesman($company)), $proposal, 'withdraw-test');

    CreditNotes::approveCard($company, $proposal);

    expect($withdrawn->ok())->toBeTrue()
        ->and(DocumentDrafts::load($company, $this->draft)->state)->toBe(Document::DRAFT)
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Withdrawn);
});

it('neproveditelná karta nevznikne', function (Closure $input, string $code) {
    $company = $this->company;
    $other = Companies::create('Svoboda');
    $foreign = Issuing::draft($other, [Issuing::freeRow()]);

    $result = Proposals::raise($company, 'approval', ['command' => ['type' => IssueInvoiceCommand::NAME, 'input' => $input(($this->input)(), $company, $this->draft, $foreign)]], $this->room);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe($code)
        ->and(CompanyContext::run($company->id, fn () => Proposal::query()->count()))->toBe(0);
})->with([
    'pole navíc' => [fn (array $input) => [...$input, 'send' => true], 'invalid_payload'],
    'chybí kanál' => [fn (array $input) => array_diff_key($input, ['channel' => 1]), 'invalid_payload'],
    'neznámý kanál' => [fn (array $input) => [...$input, 'channel' => 'pigeon'], 'invalid_payload'],
    'neznámý způsob platby' => [fn (array $input) => [...$input, 'payment_method' => 'barter'], 'invalid_payload'],
    'částka textem' => [fn (array $input) => [...$input, 'payable' => '2800'], 'total_changed'],
    'ID není UUID' => [fn (array $input) => [...$input, 'document_id' => 'not-a-uuid'], 'invalid_payload'],
    'koncept cizí firmy' => [fn (array $input, Company $company, string $draft, string $foreign) => [...$input, 'document_id' => $foreign], 'invalid_payload'],
    'jiná verze konceptu' => [fn (array $input) => [...$input, 'expected_version' => 1], 'stale_version'],
    'jiná částka' => [fn (array $input) => [...$input, 'payable' => 250000], 'total_changed'],
    'jiný otisk' => [fn (array $input) => [...$input, 'preview_digest' => str_repeat('0', 64)], 'preview_changed'],
    'jiný náhled' => [fn (array $input) => [...$input, 'preview' => [...$input['preview'], 'buyer' => 'Karel Svoboda']], 'preview_changed'],
    'lhůta mimo mez' => [fn (array $input) => [...$input, 'due_days' => 400], 'invalid_due_term'],
    'koncept dobropisu' => [fn (array $input, Company $company) => [...$input, 'document_id' => CreditNotes::draft($company, CreditNotes::invoice($company))], 'invalid_payload'],
]);

it('vystavenou fakturu karta znovu nenabídne', function () {
    CreditNotes::approveCard($this->company, ($this->card)());

    $result = Proposals::raise($this->company, 'approval', ['command' => ['type' => IssueInvoiceCommand::NAME, 'input' => [...($this->input)(), 'expected_version' => DocumentDrafts::load($this->company, $this->draft)->version]]], $this->room);

    expect($result->data['code'] ?? null)->toBe('document_already_issued');
});

it('karta v místnosti jiného zákazníka, než je zákazník zakázky, nevznikne', function () {
    $result = Proposals::raise($this->company, 'approval', ['command' => ['type' => IssueInvoiceCommand::NAME, 'input' => ($this->input)()]], Proposals::room($this->company));

    expect($result->data['code'] ?? null)->toBe('invalid_payload');
});

it('karta s textem, který neodpovídá vstupu, nevznikne', function () {
    $result = Proposals::raise($this->company, 'approval', ['text' => 'Vystavit fakturu na 28 Kč (Jan Novák)?', 'command' => ['type' => IssueInvoiceCommand::NAME, 'input' => ($this->input)()]], $this->room);

    expect($result->data['code'] ?? null)->toBe('invalid_payload');
});

it('příkaz karty je v registru pod svým jménem a vždy žádá podpis', function () {
    expect(app(IssueInvoiceCommand::class)->name())->toBe('issue_invoice')
        ->and(app(IssueInvoiceCommand::class)->requiresSignature())->toBeTrue();
});
