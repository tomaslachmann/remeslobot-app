<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\PersonalReason;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Company\Company;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\FromQuote\DiscountsLeft;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\Issuance;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\InMoneyArea;
use App\Support\Json\CanonicalJson;
use Carbon\CarbonImmutable;

/**
 * Vystaví koncept faktury z jeho položek (CONTEXT: Vystavení; ADR 0003 a 0039; #1488): doklad dostane číslo z řady
 * svého typu, položky a součty z položek konceptu ({@see DocumentContent::fromDraft()}), snapshot stran a pečeť
 * ({@see Issuance}). Položky před vystavením žijí jen v konceptu a mění je `ReviseInvoiceDraft` (#1487). Nejde to
 * vrátit a mění částku pro zákazníka, proto podpis zařízení; parťákovi za uživatele ho nahradí podepsané
 * povolení oblasti peněz ({@see InMoneyArea}, #1617; zakladatel 5. 11. 2026, #275). Zákazník doklady
 * nevystavuje.
 *
 * Řemeslník schvaluje, co viděl: vstup nese verzi konceptu, částku k úhradě z náhledu (`$payable`) a otisk celého
 * rozpisu (`$previewDigest`: položky, sazby, základ a DPH po sazbách, způsob platby, lhůta a účet). Vystavení
 * spočítá obsah znovu k dni plnění z okamžiku vystavení a se zvolenými platebními podmínkami; jiná částka skončí
 * `total_changed`, jiný rozpis při stejné částce `preview_changed`. Úprava konceptu posune verzi, takže starý
 * souhlas na nový obsah nepřejde (konflikt verze). Položka s odhadnutou sazbou a koncept bez položek se nevystaví
 * (`document_incomplete`); důvod takové položky jmenuje, proto při výmazu zákazníka zmizí ({@see PersonalReason}).
 *
 * Otázka „ceník se změnil“ (#99) u konceptu nenastává: položka konceptu drží cenu, kterou řemeslník viděl, a pozdější
 * změna ceníku ji nemění. Novou cenou ceníku se počítá jen po úpravě konceptu (`ReviseInvoiceDraft`).
 *
 * Slevy z nabídky počítá vystavení pod zámkem z toho, co je z nich právě k dispozici ({@see DiscountsLeft}, #2563). Když se
 * to od karty změnilo, nesedí částka: dostala-li slevu jiná faktura, řekne to důvod (`discount_already_given`), jinak `total_changed`.
 *
 * Bez `$bankAccountId` dostane doklad výchozí účet firmy, který viděl náhled; když se výchozí účet mezitím změnil,
 * otisk nesedí. Bezhotovostní doklad bez účtu se odmítne (`bank_account_required`) dřív, než se vezme číslo.
 * Lhůta a způsob platby přijdou vstupem (z karty je posílá Bára, #1513), bez nich převodem se lhůtou 14 dní.
 *
 * Ke schválení s podpisem ho nabízí karta `issue_invoice` ({@see self::fromApproved()}, #1160): podepsaná je pak
 * zpráva souhlasu s kartou, jinak obsah akce ({@see self::direct()}); zvenku jinou zprávu předat nejde.
 *
 * Typ, který opravuje jiný doklad (dobropis), tahle akce nevystaví: podpis u něj povolení oblasti nenahradí
 * (#275) a jeho obsah jsou opravy faktury. Vystaví ho {@see IssueCreditNote} nad týmž {@see Issuance}.
 * TODO(#487): do kontroly účetní se vystavení nespouští na skutečných dokladech (zakladatel 5. 11. 2026:
 * „Schválit, účetní do pilotu (Recommended)“).
 */
final readonly class IssueDocument implements ConcernsCustomer, CustomerNever, ExpectsVersion, GrantReplacesSignature, HasTargets, InMoneyArea, PersonalReason
{
    /**
     * @param  int  $payable  částka k úhradě z náhledu v haléřích
     * @param  string  $previewDigest  otisk náhledu, který řemeslník viděl ({@see DocumentContent::digest()})
     * @param  int  $dueDays  lhůta splatnosti ve dnech od dne vystavení
     * @param  string|null  $bankAccountId  účet firmy, na který se platí; `null` = výchozí účet firmy
     * @param  string|null  $approvedMessage  zpráva podepsaná při souhlasu s kartou ({@see self::fromApproved()})
     * @param  array<string, mixed>|null  $expectedBuyer  odběratel z karty ({@see Parties::buyer()}); jiný při vystavení je `preview_changed`
     */
    private function __construct(
        public string $documentId,
        public int $expectedVersion,
        public int $payable,
        public string $previewDigest,
        public PaymentMethod $paymentMethod = PaymentTerms::DEFAULT_METHOD,
        public int $dueDays = PaymentTerms::DEFAULT_DUE_DAYS,
        public ?string $bankAccountId = null,
        public ?string $approvedMessage = null,
        public ?array $expectedBuyer = null,
    ) {}

    /** Přímé vystavení: zařízení podepisuje obsah akce. */
    public static function direct(string $documentId, int $expectedVersion, int $payable, string $previewDigest, PaymentMethod $paymentMethod = PaymentTerms::DEFAULT_METHOD, int $dueDays = PaymentTerms::DEFAULT_DUE_DAYS, ?string $bankAccountId = null): self
    {
        return new self($documentId, $expectedVersion, $payable, $previewDigest, $paymentMethod, $dueDays, $bankAccountId);
    }

    /**
     * Vystavení ze schválené karty `issue_invoice`: vstup i podepsaná zpráva jsou z téhož návrhu, takže souhlas nejde
     * přenést na jinou fakturu. Vstup ověřil modul příkazu při vzniku karty. Odběratel z náhledu karty musí sedět
     * i při vystavení: změna fakturačních údajů nebo sloučení lidí mezi kartou a souhlasem fakturu na někoho jiného
     * nevystaví. Karta bez otisku (bezhotovostně bez účtu) skončí `bank_account_required` dřív, než se otisk porovná.
     */
    public static function fromApproved(ApprovedCommand $command): self
    {
        return self::ofCard($command->input, $command->signedMessage());
    }

    /**
     * Vystavení ze vstupu karty `issue_invoice`, dokud souhlas není: brána podle něj řekne, jestli ho dohoda povolí
     * (#1617). Provádí se jen {@see self::fromApproved()}.
     *
     * @param  array<string, mixed>  $input  ověřený vstup karty
     */
    public static function ofCard(array $input, ?string $approvedMessage = null): self
    {
        /** @var array{document_id: string, expected_version: int, payable: int, preview_digest: string|null, payment_method: string, due_days: int, bank_account_id: string|null, preview: array{buyer: array<string, mixed>}} $input */
        return new self($input['document_id'], $input['expected_version'], $input['payable'], $input['preview_digest'] ?? '', PaymentMethod::from($input['payment_method']), $input['due_days'], $input['bank_account_id'], $approvedMessage, $input['preview']['buyer']);
    }

    public function customerId(): string
    {
        return DocumentCustomer::of(AggregateLookup::find(Document::class, $this->documentId));
    }

    /** Vystavení mění jen stav ve firmě; zprávu s fakturou posílá jiný úkon. */
    public function effect(): Effect
    {
        return Effect::Internal;
    }

    /** Týká se zakázky dokladu, bez ní jeho člověka; čte je ze záznamu dokladu. */
    public function targets(): array
    {
        return [new Target(DocumentCustomer::subject(AggregateLookup::find(Document::class, $this->documentId)), Relation::Subject)];
    }

    /** Odběratel z karty; na vystaveném dokladu zůstává ve snímku. */
    public static function personalInput(): array
    {
        return ['expectedBuyer'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $document = LockedAggregate::find(Document::class, $this->documentId);
        AggregateVersion::expect($document, $this->expectedVersion);
        if ($document->state !== Document::DRAFT) {
            throw new Rejection('document_already_issued', 'Doklad už je vystavený.');
        }
        if (app(DocumentTypes::class)->get($document->doc_type)->corrects() !== null) {
            throw new Rejection('corrective_document_not_supported', 'Doklad, který opravuje jiný doklad, takhle vystavit nejde.');
        }

        DiscountsLeft::lock($document);
        $payment = PaymentTerms::resolve($this->paymentMethod, $this->dueDays, $this->bankAccountId);
        // Jeden okamžik vystavení pro den plnění i rok řady; sloupec `issued_at` drží celé sekundy.
        $issuedAt = CarbonImmutable::instance(now())->startOfSecond();
        $content = DocumentContent::fromDraft($document, Company::current()->timezone->localDate($issuedAt), $payment);
        if ($content->totals->payable !== $this->payable) {
            DiscountsLeft::assertNotTaken($document);
            throw new Rejection('total_changed', 'Částka k úhradě se od náhledu změnila.', ['payable' => $content->totals->payable]);
        }
        if (! hash_equals($content->digest(), $this->previewDigest) || ! $this->sameBuyer($document)) {
            throw new Rejection('preview_changed', 'Náhled dokladu se mezitím změnil.');
        }

        return Issuance::issue($context, $document, $content, $issuedAt);
    }

    /** Odběratel dokladu je ten z karty (bez karty se neporovnává). Pořadí klíčů z JSONB nehraje roli. */
    private function sameBuyer(Document $document): bool
    {
        return $this->expectedBuyer === null || CanonicalJson::encode(Parties::buyer($document)) === CanonicalJson::encode($this->expectedBuyer);
    }

    /**
     * Podpis váže firmu, koncept a jeho verzi, částku k úhradě a otisk rozpisu, který řemeslník viděl (i se způsobem
     * platby, lhůtou splatnosti a účtem): úprava konceptu i vystavení verzi posunou, takže týž podpis nic dalšího
     * nevystaví, a jiný rozpis ani jiné podmínky nepodepisuje.
     */
    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage ?? CanonicalJson::encode([
            'action' => 'issue_document',
            'company_id' => strtolower($actor->companyId ?? ''),
            'document_id' => strtolower($this->documentId),
            'expected_version' => $this->expectedVersion,
            'payable' => $this->payable,
            'preview_digest' => $this->previewDigest,
        ]);
    }
}
