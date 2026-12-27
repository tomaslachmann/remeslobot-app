<?php

namespace App\Domain\Assistant\Tools\RemindInvoice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanSaid;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanStops;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Outcome\ReplyDestination;
use App\Domain\Assistant\Outcome\ToolHandover;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Outcome\ToolTemplate;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CallRiskTypes;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\CardInResult\ShowsCardInResult;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\DocumentTargets;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\RequestedInvoiceReminder;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Tenancy\CompanyContext;

/**
 * Připomínka nezaplacené faktury na pokyn řemeslníka `remind_invoice(document_id, show_first?)` (#53, story #1516; zakladatel
 * 17. 12. 2026 k „připomeň jí tu nezaplacenou fakturu“: „Použít šablonu (Doporučeno)“). Tatáž zpráva jako z myšlení Hlídače
 * i po „Nezaplatil, připomeň“: šablonu, tvrzení i zákazy skládá {@see RequestedInvoiceReminder}, první nebo další připomínku
 * vybere kód podle toho, jestli k faktuře už nějaká je. Model dá jen fakturu, částku ani text ne.
 *
 * Jestli připomínka odejde, nebo počká na jeho ano, rozhoduje brána podle oblasti samostatnosti šablony jako u
 * {@see SendCustomerTemplateTool} ({@see self::callRiskTypes()}). TODO(#1521): vlastní oblast připomínek faktur; dnes jsou
 * šablony v oblasti zpráv, kterou dohoda šablonám nepovoluje, takže připomínka čeká na jeho ano vždy.
 * Než ji dohoda povolí („jednej sama“), musí být hotové:
 * 1. „odejde hned“ jen na jeho pokyn: dnes k původu `tradesman` stačí, že v tahu cokoli napsal ({@see TradesmanSaid::spoke()}),
 *    takže by i připomínka z Bářiny úvahy odešla v noci jako jeho pokyn. Buď pokyn potvrdí kontrola jako u `write_customer`,
 *    nebo zpráva mimo okno zpráv vždy počká na jeho ano;
 * 2. pozdrav, a že se zpráva nepočítá jako odpověď zákazníkovi: obojí dnes fronta pozná jen u schválené karty
 *    (`RoomMessage::approvedTemplate()`). Jedna vlastnost zprávy „šablona, kterou zahájila Bára“ pro přeověření, pozdrav i
 *    počítání odpovědí; faktura vystavená podle dohody má taky šablonu a `held_as_assistant` a pozdrav dostat nemá;
 * 3. znění ve výsledku {@see self::sent()}: text skládá systém a model ho nevidí, výsledek ho přitom vyzývá říct, co napsal.
 *
 * S povolenou oblastí zpráva odejde hned s původem `tradesman`, i mimo okno zpráv. Ke schválení jde, když ji chce napřed vidět (`show_first`), a z tahu bez jeho slov mimo
 * okno nebo nad denním stropem. Oznámení nevzniká, Bára mu to řekne v odpovědi. Přeověření před odesláním (zaplaceno,
 * čekající otázka na platbu) je podle klíče zprávy, tedy totéž. Kartu téže faktury, která už čeká, nezdvojí.
 *
 * Čeká-li otázka, jestli zákazník zaplatil, a řemeslník na ni právě tímhle pokynem odpověděl („Nezaplatil, připomeň mu to“),
 * je to odpověď na ni (zakladatel 25. 12. 2026: „Vzít jako odpověď a připravit připomínku (Doporučeno)“): nástroj vrátí, která
 * otázka čeká, a Bára odpověď zapíše přes {@see AnswerCardTool}. Jestli odpověděl, posoudí model, kód jeho slova nečte.
 */
final readonly class RemindInvoiceTool implements CallRiskTypes, Free, ShowsCardInResult
{
    public const string NAME = 'remind_invoice';

    /** TODO(#746): text pro model bez evalu. */
    private const string DESCRIPTION = 'Připomene zákazníkovi nezaplacenou fakturu, když ti to řemeslník řekne („připomeň jí tu nezaplacenou fakturu“, „Novák ještě nezaplatil, připomeň mu to“). '
        .'Zprávu složí systém z faktury: kolik zbývá zaplatit, splatnost a variabilní symbol. Funguje i podruhé, když už jedna připomínka odešla. '
        .'Platbu připomínej vždy tímhle nástrojem, ne přes write_customer, a další zprávu k ní nepiš. '
        .'Pošli document_id faktury; když ho nemáš, najdi ho přes search_records nebo get_record. Má-li zákazník nezaplacených faktur víc a z rozhovoru neplyne, kterou, zeptej se řemeslníka. '
        .'Výsledek ti řekne, jestli připomínka odešla, nebo čeká na jeho ano; dokud neodešla, neříkej, že odešla.';

    /** TODO(#746): text pro model bez evalu. */
    private const string DOCUMENT_DESCRIPTION = 'ID vystavené faktury z dřívějšího výsledku, nebo její adresa invoices/….';

    /** TODO(#746): text pro model bez evalu. */
    public const string NO_DOCUMENT = 'fakturu s tímhle document_id ve firmě nenajdu. Najdi ji přes search_records a pošli její ID.';

    /** TODO(#746): text pro model bez evalu. */
    public const string ERASED = 'zákazník má vymazané osobní údaje, takže mu není kam psát. Řekni to řemeslníkovi; na kontakt ani jméno se neptej.';

    /** Za důvodem, že čeká otázka na platbu: co s ní (`%1$s` její ID, `%2$s` co po odpovědi). TODO(#746): text pro model bez evalu. */
    public const string ANSWER_QUESTION = 'Jestli na ni řemeslník teď odpověděl, třeba „nezaplatil, připomeň mu to“, neptej se ho znovu: zapiš to jako jeho odpověď přes '.AnswerCardTool::NAME.' s proposal_id %1$s, jednou z jejích answer_choices, když mezi nimi jeho odpověď je. %2$s Když na ni neodpověděl, zeptej se ho, jestli zákazník zaplatil.';

    /** Otázka se ptá na tuhle fakturu: připomínku po odpovědi zařídí její příkaz. TODO(#746): text pro model bez evalu. */
    public const string AFTER_ANSWER = 'Připomínku pak připraví systém sám, '.self::NAME.' už kvůli ní nevolej.';

    /** Otázka tuhle fakturu nenese (u otázky není žádná, nebo jiná). TODO(#746): text pro model bez evalu. */
    public const string AFTER_OTHER_ANSWER = 'U otázky není tahle faktura, takže ji odpověď sama nepřipomene: když ji zákazník má dostat připomenutou, zavolej potom '.self::NAME.' znovu.';

    private const string FAILED = 'Připomínku platby se nepodařilo připravit, nic neodešlo';

    public function __construct(private RequestedInvoiceReminder $reminder, private CustomerOutbox $outbox, private Actions $actions, private Proposals $proposals) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'document_id' => ['type' => 'string', 'description' => self::DOCUMENT_DESCRIPTION],
                TradesmanWriting::SHOW_FIRST => ['type' => 'boolean', 'description' => TradesmanWriting::SHOW_FIRST_DESCRIPTION],
            ],
            'required' => ['document_id'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function callRiskTypes(ToolCall $call): array
    {
        return $this->reminder->areas();
    }

    /** Zákazník faktury, nikdy z argumentu modelu. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return DocumentTargets::customer($call, $turn);
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    /** Karta s připomínkou ke schválení, nebo proč nevznikne. */
    public function defer(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        $draft = $this->draft($call, $run);

        return $draft instanceof ToolOutcome ? $draft : $draft['card'];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Obnovený tah: karta nebo zpráva pod klíčem volání už je, nic se neověřuje, nezakládá ani neposílá znovu.
        $raised = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($raised !== null) {
            return self::waits($raised, $run);
        }
        $document = DocumentTargets::id($call);
        $person = $this->person($call, $run->turn);
        if ($document !== null && $this->outbox->hasMessageIn($run->turn->companyId, [$this->key($run, $document)])) {
            return self::sent($run, $person);
        }
        $draft = $this->draft($call, $run);
        if ($draft instanceof ToolOutcome) {
            return $draft;
        }
        $origin = app(TradesmanSaid::class)->spoke($run) ? InitiatedBy::Tradesman : InitiatedBy::Assistant;
        if (($call->input[TradesmanWriting::SHOW_FIRST] ?? false) === true || ($origin === InitiatedBy::Assistant && self::held($run, $draft['room']))) {
            return self::waits($this->proposals->raise($run->actor(), $run->approval($call, $draft['card'])), $run);
        }

        return self::sent($run, $person, new ToolHandover(
            template: new ToolTemplate($draft['template'], $draft['claims'], $this->key($run, $draft['document'])),
            destination: new ReplyDestination($draft['room'], $origin, TradesmanWriting::NOT_SENT),
            jobId: $draft['job_id'],
        ));
    }

    /**
     * Připomínka faktury z volání: místnost zákazníka, šablona s tvrzeními a karta s ní; nebo výsledek pro model, proč
     * nevznikne (doklad není, zákazník vymazaný nebo bez kontaktu, zákaz, zaplaceno, čeká otázka na platbu), či že táž
     * připomínka už na jeho ano čeká. Čte ve firmě tahu.
     *
     * @return array{document: string, room: string, template: string, claims: list<TemplateClaim>, job_id: string|null, card: Deferral}|ToolOutcome
     */
    private function draft(ToolCall $call, ToolRun $run): array|ToolOutcome
    {
        $company = $run->turn->companyId;

        return CompanyContext::run($company, function () use ($call, $run, $company): array|ToolOutcome {
            $id = DocumentTargets::id($call);
            $document = $id === null ? null : Document::query()->find($id);
            if ($document === null) {
                return self::refused(self::NO_DOCUMENT);
            }
            if (ErasedCustomerDocuments::includes($document)) {
                return self::refused(self::ERASED);
            }
            $person = Person::query()->with('identifiers')->findOrFail(DocumentCustomer::of($document));
            // Kontakt z kontejneru až při volání: registr nástrojů žije celý běh workeru.
            $room = app(ReachableRoom::class)->open($run->actor(), $person->id, $run->idempotencyKey);
            if ($room === null) {
                return self::nothingSent(TradesmanWriting::UNREACHABLE);
            }
            try {
                $draft = $this->reminder->draft($company, $room, $document->id);
            } catch (Rejection $rejection) {
                return self::rejected($rejection);
            }
            $waiting = $this->reminder->waiting($company, $document->id);
            if ($waiting !== null) {
                return CardInResult::waiting(self::nothingSent(ProposeDecision::PENDING)->waitingCard($waiting->id), $waiting);
            }
            $question = app(CustomerCard::class)->sentence($company, [$person->cardLabel()]);

            return [
                'document' => $document->id,
                'room' => $room,
                'template' => $draft['template'],
                'claims' => $draft['claims'],
                'job_id' => $draft['job_id'],
                'card' => SendCustomerTemplateTool::card($room, $question, $draft['text'], $draft['template'], $draft['ids']),
            ];
        });
    }

    /** Nic neodešlo a není to chyba: ani s povolenou oblastí není co oznamovat ({@see ToolNotice::byAgreement()}), řekne to Bára v odpovědi. */
    private static function nothingSent(string $text): ToolOutcome
    {
        return new ToolOutcome($text, notice: ToolNotice::byAgreement());
    }

    /** Drží zprávu z vlastní iniciativy okno zpráv nebo denní strop? */
    private static function held(ToolRun $run, string $room): bool
    {
        return CompanyContext::run($run->turn->companyId, fn (): bool => app(TradesmanStops::class)->ownInitiative($room) !== null);
    }

    private function key(ToolRun $run, string $document): string
    {
        return $this->reminder->messageKey($document, TurnKey::template($run->idempotencyKey));
    }

    /** Připomínka odchází; komu, nese výsledek jako fakt stejně jako u `write_customer`. */
    private static function sent(ToolRun $run, ?string $person, ToolHandover $handover = new ToolHandover): ToolOutcome
    {
        return new ToolOutcome(TradesmanWriting::SENT.app(CustomerCard::class)->recipientFact($run->turn->companyId, $person), notice: ToolNotice::byAgreement(), handover: $handover);
    }

    /** Připomínka čeká na jeho ano, stejný výsledek jako z brány ({@see ProposeDecision}). */
    private static function waits(Result $raised, ToolRun $run): ToolOutcome
    {
        return CardInResult::raised(ProposeDecision::raised($raised, self::FAILED), $run->turn->companyId);
    }

    /**
     * Proč připomínka nevznikla; u čekající otázky na platbu i která to je a co s ní. Otázka zůstává na řadě ({@see ToolOutcome::about()}):
     * když se Bára jen doptá, je jeho další věta odpověď na ni. Rada platí jen o slovech tohoto tahu, do paměti nástrojů se neuloží.
     */
    private static function rejected(Rejection $rejection): ToolOutcome
    {
        $question = $rejection->data[RequestedInvoiceReminder::QUESTION] ?? null;
        if (! is_string($question)) {
            return ToolOutcome::error($rejection->getMessage());
        }
        $then = ($rejection->data[RequestedInvoiceReminder::ON_INVOICE] ?? false) === true ? self::AFTER_ANSWER : self::AFTER_OTHER_ANSWER;

        return ToolOutcome::error($rejection->getMessage().' '.sprintf(self::ANSWER_QUESTION, $question, $then))->about($question)->inAnswer();
    }

    private static function refused(string $reason): ToolOutcome
    {
        return ToolOutcome::error(sprintf(RequestedInvoiceReminder::REFUSED, $reason));
    }
}
