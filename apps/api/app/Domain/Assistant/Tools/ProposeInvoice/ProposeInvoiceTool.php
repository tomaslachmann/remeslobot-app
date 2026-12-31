<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceCards;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceTerms;
use App\Domain\Assistant\Tools\InvoiceCard\IssueByAgreement;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Drafts\FromQuote\DiscountsLeft;
use App\Domain\Documents\Drafts\Sources\KeptSources;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Proposals\Proposal;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Support\Tenancy\CompanyContext;

/**
 * Faktura z věty řemeslníka `propose_invoice` (#1506, UC-1 story #51): psaná i hlasem řečená věta je zpráva v rozhovoru,
 * jedna cesta. Model pošle zakázku (nebo zákazníka) a položky jako strukturovaná data; kód zakázku ověří
 * ({@see InvoiceJob}; stav ani předchozí faktury nerozhodují), převede položky ({@see SaidInvoiceLines}), založí koncept faktury (`CreateDocumentDraft`), nebo
 * použije čekající koncept zakázky, zapíše do něj úplný seznam položek (`ReviseInvoiceDraft`, částky jen
 * `DocumentTotals`) a založí kartu k vystavení ({@see InvoiceCards}). Bára řekne částku z výsledku a u další
 * faktury na zakázku i jednou větou, co už je vyfakturováno ({@see JobInvoiced}). Zákazník bez zakázky, nebo faktura,
 * o které model řekne, že k žádné zakázce nepatří (`without_job`), dostane koncept na člověka (ADR 0002, #1880); ten
 * se znovu použije podle člověka a věta o vyfakturovaném na zakázce u něj není. Fakturu
 * vystaví a zákazníkovi pošle řemeslník souhlasem s podpisem na kartě (#277), nebo na jeho slova dohoda, kterou podepsal
 * (`intent`, `said`, {@see IssueByAgreement}, #1617); jinak se nic nevystaví ani neodejde.
 *
 * Dokud vystavení něco brání, karta nevznikne a koncept zůstane ({@see InvoiceCards}; zakladatel 4. 12. 2026 ze živého
 * zkoušení). Když to řemeslník doplní, Bára zavolá nástroj znovu: položky beze změny verzi konceptu neposunou, karta
 * vznikne nad týmž konceptem, nová karta s jiným náhledem starou nahradí a stejná karta podruhé nevznikne
 * ({@see CommandCards}). Úplný seznam položek je i tvar úpravy větou (#1509, UC-3): výsledek nese `invoice_id`, verzi
 * a položky s čísly ({@see InvoiceDraftFacts}); úpravu Bára pošle s nimi a koncept určí {@see InvoiceDraftTarget}
 * (vystavená faktura → dobropis, zastaralá verze → aktuální položky a otázka, nic se nezmění). Faktura z přijaté
 * nabídky (`quote_id`, #1539) je jen jiný zdroj zakázky, položek a slev ({@see QuoteInvoice}, #2563), dál stejná cesta.
 *
 * Lhůtu splatnosti, způsob platby a účet pošle model, nebo je doplní kód ({@see SaidPaymentTerms}, #1513); ověří se
 * spolu s položkami dřív, než se cokoli zapíše. U zákazníka s dohodami kód lhůtu ani způsob sám nedoplní a vrátí
 * Báře dohody ({@see AgreedPaymentTerms}, #1876). `lines: null` položky čekajícího konceptu nechá a změní jen podmínky;
 * jinak seznam položek nahrazuje celý koncept jako dosud.
 *
 * Třída nástroje je založení konceptu (volné za uživatele, jako `propose_credit_note`): koncept nic neposílá. Jen
 * v režimu řemeslník; vlastníka od člena nástroj nerozlišuje.
 */
final readonly class ProposeInvoiceTool implements TurnTool
{
    public const string NAME = 'propose_invoice';

    private const string FAILED = 'Karta faktury nešla založit';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string LINES_REQUIRED = InvoiceJob::NOT_PROPOSED.'faktura zatím nemá žádné položky, pošli lines se všemi položkami.';

    /** Čím zrušit „jen náklad“ (#1466), za důvodem odmítnuté položky; bez zdroje by nákup šel přeúčtovat podruhé. TODO(#746): text pro model bez evalu. */
    public const string REOPEN_COST = ' Volbu zruší clarify_cost s cost_id a billing rebill; pak pošli propose_invoice znovu a u té položky zase cost_id a receipt_item. Bez cost_id ji neposílej, jinak by ji šlo přeúčtovat podruhé.';

    /** Za úpravou, po které zmizela položka se slevou (#2563), stejně jako u nabídky. TODO(#746): změna textu pro model bez evalu. */
    public const string DISCOUNT_GONE = ' Sleva na položku, která ve faktuře už není, zmizela s ní: %s. Řekni to řemeslníkovi.';

    /** Místo pro větu o čekající kartě, kterou k výsledku připíše jádro tahu (`WaitingStepNote`, do 200 znaků). */
    private const int WAITING_NOTE = 300;

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Založí z toho, co řemeslník řekl, koncept faktury zakázky nebo zákazníka bez zakázky, a když fakturu jde vystavit, i kartu k vystavení, kterou řemeslník schválí. '
        .'Faktura není cenová nabídka: když chce nabídku, připrav ji nástrojem draft_quote. '
        .'Zakázka může mít víc faktur a stav zakázky nerozhoduje: fakturovat jde i hotovou, starou nebo zrušenou zakázku. '
        .'Pošli job_id zakázky; když ho nemáš, pošli jméno zákazníka v name (nebo jeho person_id) a nástroj vezme jeho jedinou zakázku, jinak ti řekne, na co se zeptat. '
        .'Když zákazník žádnou zakázku nemá, faktura vznikne na něj bez zakázky; zakázku kvůli faktuře nezakládej. '
        .'Když řemeslník řekne, že faktura k žádné zakázce nepatří, pošli without_job true, job_id null a zákazníka v name nebo person_id. '
        .'Seznam položek je vždy úplný: čeká-li u zakázky nebo zákazníka koncept, nahradí všechny jeho položky a nová karta nahradí starou, takže pošli všechny položky, které mají na faktuře být, i ty dřívější. '
        .'Úpravu faktury, kterou už máš z výsledku (jiná cena, množství, sazba, položka navíc nebo pryč), pošli s jejím invoice_id a version a s úplným seznamem: položky z výsledku, jen ta, kterou řemeslník měnil, je změněná; u položek, které neměnil, pošli hodnoty z výsledku beze změny, i unit_price u položky z ceníku. Když z jeho slov nepoznáš, kterou položku myslí, zeptej se ho a nic neposílej. '
        .'Fakturu z nabídky, kterou zákazník přijal, pošli s jejím quote_id a s lines null: položky i ceny vezme nástroj z přijaté verze; chce-li řemeslník i položky navíc, pošli ji s intent prepare a přidej je potom úpravou s invoice_id. '
        .'U nové položky z ceníku pošli price_list_item_id z výsledku hledání; jednotku a cenu jen tehdy, když je řemeslník řekl. '
        .'U ostatních položek pošli jednotku a cenu za jednotku, jak je řekl; cenu za celou práci pošli s jednotkou lump_sum a množstvím 1. '
        .'Sazbu DPH pošli, jen když ji řekl. Nic nedopočítávej a nedomýšlej; když cenu nebo jednotku neřekl, zeptej se ho. '
        .'Částku faktury ti vrátí nástroj; řekni ji tak, jak je. Fakturu vystaví, a jde-li to, pošle zákazníkovi odkaz na ni jeho souhlas; výsledek ti řekne kudy, nebo proč neodejde. '.CardAnswerHints::IN_PHONE_SIGNED.' '
        .'Máte-li dohodu, že faktury vystavuješ sama, vystaví a pošle ji s intent issue hned ta dohoda, bez dalšího souhlasu, a vrátit to nejde. Co se opravdu stalo, řekne výsledek. '
        .'Když vystavení něco brání (účet, údaje firmy nebo zákazníka, sazba), uloží se jen koncept a karta nevznikne: výsledek ti řekne, co chybí a čím to doplnit. '
        .'Až to řemeslník doplní, zavolej propose_invoice znovu se stejnými položkami a stejnými podmínkami a karta vznikne nad týmž konceptem. '
        .'Lhůtu splatnosti a způsob platby pošli, jak je řemeslník řekl nebo jak si je u zákazníka pamatuješ; jinak null a nástroj je doplní.';

    public function __construct(private Actions $actions, private CommandCards $cards, private InvoiceCards $invoiceCards, private AgreedPaymentTerms $agreed) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $nullable = fn (string $type, string $description) => ['type' => [$type, 'null'], 'description' => $description];

        return new Tool(self::NAME, self::DESCRIPTION, (string) json_encode([
            'type' => 'object',
            'properties' => [
                'invoice_id' => $nullable('string', 'ID upravované faktury z výsledku propose_invoice; null u nové faktury.'),
                'version' => $nullable('integer', 'Verze upravované faktury z výsledku propose_invoice; null u nové faktury.'),
                'job_id' => $nullable('string', 'ID zakázky z kontextu nebo z výsledku hledání; null, když znáš jen zákazníka nebo posíláš invoice_id.'),
                'name' => $nullable('string', 'Jméno zákazníka v 1. pádě, když job_id nemáš; jinak null.'),
                'person_id' => $nullable('string', 'ID nebo adresa zákazníka (people/…) z předchozího výsledku, když jménu odpovídalo víc lidí; jinak null.'),
                'quote_id' => $nullable('string', 'ID nebo adresa (quotes/…) přijaté nabídky z accepted_quotes v záznamu zakázky (get_record) nebo z kontextu, když má faktura převzít její položky; pak lines null. Jinak null.'),
                'without_job' => ['type' => 'boolean', 'description' => 'true jen tehdy, když řemeslník řekl, že faktura k žádné zakázce nepatří; pak job_id null. U úpravy faktury s invoice_id nerozhoduje. Jinak false.'],
                'lines' => ['type' => ['array', 'null'], 'description' => 'Všechny položky faktury v pořadí; null, když měníš jen splatnost nebo způsob platby čekajícího konceptu – položky zůstanou.', 'items' => SaidInvoiceLines::schema(sourced: true)],
                // TODO(#746): změna textu pro model bez evalu (věta o dohodě, #1876).
                'due_days' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => PaymentTerms::MAX_DUE_DAYS, 'description' => 'Lhůta splatnosti ve dnech od vystavení (0–365), jak ji řemeslník řekl nebo jak si ji u zákazníka pamatuješ; null nechá lhůtu čekající karty téhle faktury, jinak z poslední faktury zákazníka, jinak 14 dní. Když řemeslník řekne, že to tak zákazník má vždycky, nabídni mu dohodu (propose_rule).'],
                'payment_method' => ['type' => ['string', 'null'], 'enum' => [PaymentMethod::Cash->value, PaymentMethod::Cashless->value, null], 'description' => 'cash, když řemeslník řekl, že zákazník platí hotově; cashless převodem; null nechá způsob čekající karty téhle faktury, jinak z poslední faktury zákazníka, jinak převod.'],
                ...IssueByAgreement::schema(),
                'bank_account_id' => $nullable('string', 'ID účtu z list_bank_accounts, když řemeslník řekl, na jaký účet; null nechá účet čekající karty téhle faktury, jinak výchozí účet. Zpět na výchozí účet: pošli jeho ID z list_bank_accounts.'),
            ],
            'required' => ['invoice_id', 'version', 'job_id', 'name', 'person_id', 'quote_id', 'without_job', 'lines', 'due_days', 'payment_method', 'bank_account_id'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function riskType(): string
    {
        return CreateDocumentDraft::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        // Upravovaná faktura (#1509) určí zákazníka sama, nabídka (#1539) zákazníkem své zakázky; jinak zákazník zakázky z `job_id`.
        $target = CompanyContext::run($turn->companyId, fn () => InvoiceDraftTarget::given($call));

        return $target instanceof Document ? CompanyContext::run($turn->companyId, fn () => DocumentCustomer::of($target)) : QuoteInvoice::customerOf($call, $turn) ?? JobPerson::ofJob($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    /**
     * Karta faktury s částkou z kódu, nebo proč nevznikla. Obnovený tah se nejdřív zeptá, jestli kartu už vyřídila dohoda, nebo jestli vznikla:
     * koncept mezitím vystavený by jinak vedl k novému. Koncept založí jen jednou a položky zapíše jen jednou (klíče
     * z volání). Obnovený tah řekne tutéž částku, důvody i větu o vyfakturovaném; výčet položek nahrazených z čekajícího
     * konceptu a změněných položek ne, ty se dají říct jen při zápisu.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $settled = $this->invoiceCards->settled($run);
        if ($settled !== null) {
            return $settled;
        }
        $company = $run->turn->companyId;
        $restored = $this->cards->raised($run, self::FAILED);
        if ($restored !== null) {
            $input = $restored->proposalId === null ? null : CompanyContext::run($company, fn () => data_get(Proposal::query()->find($restored->proposalId)?->payload, 'command.input'));
            $draft = CompanyContext::run($company, fn () => Document::query()->find(data_get($input, 'document_id')));

            // Obnovený tah vrátí už založenou kartu dřív, než se podmínky použijí (`CommandCards::raise`): výchozí se jen předávají.
            return $draft instanceof Document ? $this->card($call, $run, $draft, new InvoiceTerms, '') : $restored;
        }
        // Faktura z přijaté nabídky (#1539): zakázka a položky z nabídky; jinak úprava faktury z výsledku (#1509, koncept
        // z `invoice_id` a verze), jinak zakázka nebo zákazník jako dosud.
        $quote = CompanyContext::run($company, fn () => QuoteInvoice::of($call, $run->turn));
        if ($quote instanceof ToolOutcome) {
            return $quote;
        }
        $target = $quote === null ? CompanyContext::run($company, fn () => InvoiceDraftTarget::of($call)) : null;
        if ($target instanceof ToolOutcome) {
            return $target;
        }
        $owner = $quote->job ?? CompanyContext::run($company, fn () => $target === null ? InvoiceJob::of($call, $run->turn) : InvoiceDraftTarget::owner($target, $call, $run->turn));
        if ($owner instanceof ToolOutcome || CompanyContext::run($company, fn () => ErasedCustomerDocuments::ownedBy($owner))) {
            return $owner instanceof ToolOutcome ? $owner : ToolOutcome::error(InvoiceJob::ERASED);
        }
        // Položky i podmínky se ověří dřív, než se cokoli zapíše.
        $said = $call->input['lines'] ?? null;
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        try {
            [$existing, $lines, $given, $discounted, $terms, $missing] = CompanyContext::run($company, function () use ($call, $owner, $target, $quote, $said, $subject): array {
                $existing = $target ?? InvoiceJob::draft($owner);
                // Žádné položky z volání, z nabídky ani v konceptu: `lines` null i prázdné znamená totéž.
                $missing = $quote === null && ($said === null || $said === []) && ($existing === null || DraftLines::of($existing) === []);
                $lines = $quote->lines ?? ($said === null || $missing ? null : SaidInvoiceLines::from($said, $existing === null ? [] : DraftLines::of($existing)));
                // O slevě na jiné faktuře se mluví, jen když ji koncept nesl nebo se bere z nabídky.
                $given = $quote?->discounts->given() ?? ($existing === null ? [] : DiscountsLeft::takenFrom($existing));
                $discounted = $existing !== null && DiscountsLeft::changedSince($existing);

                return [$existing, $lines, $given, $discounted, SaidPaymentTerms::of($call, $subject, $existing, InvoiceJob::customerId($owner)), $missing];
            });
        } catch (Rejection $rejection) {
            return ToolOutcome::error(InvoiceJob::NOT_PROPOSED.$rejection->getMessage());
        }
        if ($missing) {
            return CompanyContext::run($company, fn () => QuoteInvoice::missingLines($owner));
        }
        // Zákazník s dohodami: podmínky, které by kód doplnil sám, napřed podle dohody (#1876); nic se nezapíše.
        $agreed = CompanyContext::run($company, fn () => $this->agreed->ask($terms, $owner, $run->turn->startedAt));
        if ($agreed !== null) {
            return $agreed;
        }
        $draft = $existing ?? $this->draft($owner, $run);
        if ($draft instanceof ToolOutcome) {
            return $draft;
        }
        $before = CompanyContext::run($company, fn () => DraftLines::of($draft));
        // Bez položek z volání zůstanou uložené; zapíšou se znovu, jen když se mezitím změnilo, kolik slevy je k dispozici.
        $replaced = $this->revise($draft, $before, $lines ?? $before, $discounted, $quote?->quoteId, $run);
        if ($replaced instanceof ToolOutcome) {
            return $replaced;
        }
        // Odkud položky jsou a co faktura nese za slevu.
        $from = ($quote === null ? '' : QuoteInvoice::SENTENCE)
            .CompanyContext::run($company, fn () => InvoiceDiscounts::sentence($draft->refresh(), $quote !== null, $lines !== null || $discounted, $given));

        return $this->card($call, $run, $draft, $terms->terms, $terms->sentence().$from, $before, $replaced);
    }

    /**
     * Karta nad konceptem s podmínkami `$terms`, větou podle toho, komu koncept patří ({@see InvoiceJob::aside()}), a větou
     * o podmínkách a položkách; u konceptu i s nerozhodnutými nákupy zakázky ({@see UnbilledReceiptItems::said()}). Ty se
     * vejdou do zbytku stropu paměti nástrojů: delší výsledek by nahradila značka a s ním i `invoice_id` a verzi.
     *
     * @param  ?list<DraftLine>  $before  položky konceptu před zápisem; `null` u obnoveného tahu
     * @param  string  $changed  co zápis v položkách změnil a na co se zeptat; u faktury, kterou už vyřídila dohoda, se neříká
     */
    private function card(ToolCall $call, ToolRun $run, Document $draft, InvoiceTerms $terms, string $said, ?array $before = null, string $changed = ''): ToolOutcome
    {
        $outcome = $this->invoiceCards->raise($call, $run, $draft->id, $terms);
        if ($outcome->isError) {
            return $outcome;
        }

        // Koncept s čísly položek a verzí pro další úpravu (#1509); obnovený tah po vystavení už koncept nemá.
        return InvoiceJob::touching($draft, CompanyContext::run($run->turn->companyId, function () use ($outcome, $run, $draft, $said, $before, $changed): ToolOutcome {
            $text = $outcome->text.InvoiceJob::aside($draft).$said.(InvoiceCards::answered($outcome) ? '' : $changed);
            if ($draft->refresh()->state !== Document::DRAFT) {
                return $outcome->saying($text);
            }
            $facts = "\n\n".InvoiceDraftFacts::of($draft);
            $room = app(ToolMemory::class)->replayLimit($run->turn) - self::WAITING_NOTE - mb_strlen($text.$facts);
            $purchases = UnbilledReceiptItems::of($draft);

            // Částky účtenek ve výsledku patří nákladům: jejich změna snímek v paměti nástrojů zastará (#2384).
            return $outcome->saying($text.UnbilledReceiptItems::said($purchases, $draft, $before, $room).$facts)->watching(UnbilledReceiptItems::addresses($purchases));
        }));
    }

    /** Nově založený koncept faktury zakázky, nebo člověka bez zakázky (klíč z volání, takže obnovený tah nezaloží druhý). */
    private function draft(Job|Person $owner, ToolRun $run): Document|ToolOutcome
    {
        $created = $this->actions->run($run->actor(), InvoiceJob::create($owner), "{$run->idempotencyKey}:draft");
        $id = $created->data['document_id'] ?? null;
        if (! $created->ok() || ! is_string($id)) {
            return ToolOutcome::fromAction($created, InvoiceJob::NOT_PROPOSED.(string) $created->reason);
        }

        return CompanyContext::run($run->turn->companyId, fn () => Document::query()->findOrFail($id));
    }

    /**
     * Zapíše úplný seznam položek do konceptu; stejné položky verzi neposunou (karta nad nimi se nemění). Vrátí větu
     * o položkách, které koncept měl a nový seznam nemá ({@see ReplacedLines}), o změněných a přidaných položkách
     * ({@see ChangedLines}) a o položkách za nákupní cenu s DPH navíc ({@see PurchasePricedLines}), nebo proč zápis
     * neprošel. Koncept, který se změnil mezi kontrolou verze a zápisem, vrátí Báře aktuální koncept jako zastaralá verze ({@see InvoiceDraftTarget::stale()}).
     *
     * Slevy zapisuje úprava konceptu sama: z přijaté nabídky `$quoteId`, jinak nechá slevy konceptu. Sleva na položku, která v konceptu už není, zmizí s ní
     * a věta to řekne.
     *
     * @param  list<DraftLine>  $before  položky konceptu před zápisem
     * @param  list<DraftLine>  $lines
     * @param  bool  $discounted  koncept nese jinou slevu, než jaká je teď k dispozici
     */
    private function revise(Document $draft, array $before, array $lines, bool $discounted, ?string $quoteId, ToolRun $run): string|ToolOutcome
    {
        // Zdroj položek, které v konceptu už jsou, drží server (#1464), ne opis modelu; stejně ho převezme úprava konceptu.
        // Bez toho by nezměněný seznam bez ID prošel do akce, posunul verzi a nahradil kartu s prázdnou změnou.
        $lines = KeptSources::onto($before, $lines);
        $same = ! $discounted && ($quoteId === null || $quoteId === $draft->quote_id);
        if ($same && count($before) === count($lines) && array_filter(array_map(fn (DraftLine $line, DraftLine $old) => $line->changedFields($old), $lines, $before)) === []) {
            return '';
        }
        $result = $this->actions->run($run->actor(), new ReviseInvoiceDraft($draft->id, $draft->version, $lines, $quoteId), "{$run->idempotencyKey}:lines");
        if ($result->outcome === Outcome::Conflict) {
            return CompanyContext::run($run->turn->companyId, fn () => InvoiceDraftTarget::stale($draft->refresh()));
        }
        $line = $result->data['line'] ?? null;
        // Nový koncept položky nemá: změny se říkají jen u konceptu, který už položky měl.
        /** @var list<array{line: int, change: string, fields: list<string>}> $changes */
        $changes = $before === [] ? [] : $result->data['changes'] ?? [];

        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, InvoiceJob::NOT_PROPOSED.(is_int($line) ? "položka {$line}: " : '').(string) $result->reason.($result->rejectionCode('') === 'cost_only' ? self::REOPEN_COST : ''));
        }

        /** @var list<array<string, mixed>> $droppedData */
        $droppedData = $result->data['dropped_discounts'] ?? [];
        // Název položky, na které sleva byla, je z konceptu před úpravou.
        $dropped = DraftLines::spokenDiscounts(array_values(array_filter(array_map(AppliedDiscount::from(...), $droppedData))), $before);
        $gone = $dropped === [] ? '' : sprintf(self::DISCOUNT_GONE, implode(', ', $dropped));

        // Fakta o nákupní ceně nových položek (živá zkouška 33) jsou ze zapsaného seznamu, ne z opisu modelu.
        return CompanyContext::run($run->turn->companyId, fn () => ReplacedLines::sentence($before, $lines).ChangedLines::sentence($changes, $lines).$gone.PurchasePricedLines::sentence($lines));
    }
}
