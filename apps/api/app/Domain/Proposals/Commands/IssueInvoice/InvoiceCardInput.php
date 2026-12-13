<?php

namespace App\Domain\Proposals\Commands\IssueInvoice;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Proposals\Commands\IssueInvoice\Blockers\IssueBlockers;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Vstup karty „Vystavit a poslat“ (`issue_invoice`, #1160) z konceptu faktury: verze konceptu, platební podmínky,
 * kanál a náhled, jak ho řemeslník uvidí. Položky a součty jsou z `DocumentTotals` stejně jako u vystavení
 * ({@see DocumentContent::fromDraft()}): se stejnými podmínkami vyjde táž částka k úhradě a týž otisk, takže karta
 * neukáže jinou částku, než jaká se vystaví. Skládá ho založení karty i ověření karty
 * ({@see IssueInvoiceCommand::validate()}), jinde se neskládá. Čte ve firmě z kontextu volajícího.
 *
 * Karta vznikne nad každým konceptem faktury s položkami, i když se zatím nevystaví: co vystavení brání, nese
 * `preview.blockers` ({@see IssueBlockers}) a co jen chybí na dokladu, `preview.warnings`. Bezhotovostně bez účtu
 * firmy karta nemá otisk (`preview_digest: null`). Odběratel je v náhledu celý, jak by ho vystavení zapečetilo;
 * vystavení ho porovná znovu (`IssueDocument::fromApproved()`). Lhůta je ve dnech od vystavení: den splatnosti
 * určí až vystavení a karta nevyprší.
 *
 * @phpstan-type Reason array{code: string, reason: string}
 * @phpstan-type CardInput array{document_id: string, expected_version: int, payable: int, preview_digest: string|null, payment_method: string, due_days: int, bank_account_id: string|null, channel: string|null, preview: array<string, mixed>}
 */
final class InvoiceCardInput
{
    /** Pole vstupu karty v pořadí kontraktu. */
    public const array FIELDS = ['document_id', 'expected_version', 'payable', 'preview_digest', 'payment_method', 'due_days', 'bank_account_id', 'channel', 'preview'];

    /** Upozornění, které vystavení nebrání (#1454): údaj o zápisu v rejstříku (§ 435 OZ) firma nemá. */
    private const array NO_REGISTRY_ENTRY = ['code' => 'registry_entry_missing', 'reason' => 'Na faktuře bude chybět údaj o zápisu v rejstříku; faktura platí i tak, doplnit ho jde v údajích firmy.'];

    private const string CODE = 'invalid_payload';

    /** Účet, který firma nemá (cizí, neznámý, ne-UUID). */
    private const string UNKNOWN_ACCOUNT = 'Bankovní účet karty firma nemá.';

    /**
     * Koncept faktury s ID `$id`, který karta smí nabídnout; jinak odmítnutí dřív, než se skládá náhled.
     *
     * @throws Rejection `invalid_payload` (ID není UUID, koncept neexistuje, není faktura), `document_already_issued`
     */
    public static function draft(mixed $id): Document
    {
        $draft = is_string($id) && Str::isUuid($id) ? Document::query()->find($id) : null;
        if ($draft === null) {
            throw new Rejection(self::CODE, 'Koncept faktury neexistuje.');
        }
        if ($draft->doc_type !== InvoiceType::NAME) {
            throw new Rejection(self::CODE, 'Karta vystaví jen fakturu.');
        }
        if ($draft->state !== Document::DRAFT) {
            throw new Rejection('document_already_issued', 'Doklad už je vystavený.');
        }

        return $draft;
    }

    /**
     * Vstup karty nad konceptem `$draft` ({@see self::draft()}) v jeho aktuální verzi.
     *
     * @param  int  $dueDays  lhůta ve dnech od vystavení; výchozí podmínky jsou {@see PaymentTerms::DEFAULT_METHOD} a
     *                        {@see PaymentTerms::DEFAULT_DUE_DAYS}
     * @param  string|null  $bankAccountId  účet firmy; `null` = výchozí účet firmy
     * @param  string|null  $channel  kanál, kterým faktura po vystavení odejde; `null` = kanál zatím není
     * @return CardInput
     *
     * @throws Rejection `document_lines_required`, `invalid_due_term`, odmítnutí položek a výpočtu; `invalid_payload`,
     *                   když účet `$bankAccountId` firma nemá
     */
    public static function of(Document $draft, PaymentMethod $method, int $dueDays, ?string $bankAccountId = null, ?string $channel = null): array
    {
        [$terms, $paymentRejection] = self::terms($method, $dueDays, $bankAccountId);
        $day = Company::current()->today();
        $draftLines = DraftLines::of($draft);
        $priced = DocumentContent::priced($draftLines, $day, $method);
        $lines = $priced->content();
        $totals = $priced->totals->toArray();
        $supplier = Parties::supplier(Company::current(), $terms?->bankAccount);
        $facts = new InvoiceDraftFacts($draft, $day, $lines, $supplier, Parties::buyer($draft), $terms, $paymentRejection);

        return [
            'document_id' => $draft->id,
            'expected_version' => $draft->version,
            'payable' => $priced->totals->payable,
            'preview_digest' => $terms === null ? null : DocumentContent::ofPriced($priced, $day, $terms)->digest(),
            'payment_method' => $method->value,
            'due_days' => $dueDays,
            'bank_account_id' => $bankAccountId,
            'channel' => $channel,
            'preview' => [
                'buyer' => $facts->buyer,
                'lines' => array_map(fn (array $line, array $computed, DraftLine $draftLine) => [
                    'name' => $line['name'],
                    'quantity' => $line['quantity'],
                    'unit' => $line['unit'],
                    'unit_price' => $line['unit_price'],
                    'vat_code' => $line['vat_code'],
                    'vat_rate_bp' => $line['vat_rate_bp'],
                    'vat_estimated' => $draftLine->vatEstimated,
                    'total' => $computed['total'],
                ], $lines, $totals['lines'], $draftLines),
                'recap' => $totals['recap'],
                'base' => $totals['base'],
                'vat' => $totals['vat'],
                'total' => $totals['total'],
                'cash_rounding' => $totals['cash_rounding'],
                'bank_account' => $terms?->bankAccount,
                // Snímek z okamžiku vzniku karty: vystavení rozhoduje podle skutečného stavu. TODO(#1506): po doplnění
                // údaje Bára kartu založí znovu, aby vyřešený důvod nevypínal schválení.
                'blockers' => IssueBlockers::of($facts),
                'warnings' => $supplier['registry_entry'] === null ? [self::NO_REGISTRY_ENTRY] : [],
                // Proč faktura bez kanálu neodejde (#277): text karty i Bára to řeknou po pravdě.
                'unsent' => $channel === null ? self::unsentReason($draft) : null,
            ],
        ];
    }

    /**
     * Platební podmínky ze vstupu uložené karty (způsob platby, lhůta ve dnech, účet firmy nebo `null`), jak je ověřilo
     * její založení; `null`, když je vstup nenese. Jedno čtení pro nástroje v rozhovoru (`InvoiceTerms::ofCard()`)
     * i pro úpravu položek z karty (`InvoiceCardLines`).
     *
     * @return array{PaymentMethod, int, string|null}|null
     */
    public static function termsOf(mixed $input): ?array
    {
        $method = data_get($input, 'payment_method');
        $method = is_string($method) ? PaymentMethod::tryFrom($method) : null;
        $days = data_get($input, 'due_days');
        $account = data_get($input, 'bank_account_id');

        return $method === null || ! is_int($days) || ($account !== null && ! is_string($account)) ? null : [$method, $days, $account];
    }

    /**
     * Kanál, kterým faktura z konceptu po vystavení odejde ({@see IssueInvoiceCommand}); `null`, když zákazník nemá
     * kudy psát nebo řekl „nepište mi“ ({@see PortalMessages::defaultChannel()}). Koncept zakázky i koncept na člověka
     * bez zakázky (#1907) stejně.
     */
    public static function defaultChannel(Document $draft): ?string
    {
        return app(PortalMessages::class)->defaultChannel(PortalMessageRecipient::ofDocument($draft));
    }

    /** Proč faktura z konceptu neodejde ({@see PortalMessageOutcome}). */
    private static function unsentReason(Document $draft): string
    {
        return app(PortalMessages::class)->unsentReason(PortalMessageRecipient::ofDocument($draft));
    }

    /**
     * Platební podmínky karty, nebo proč je bez účtu firmy sestavit nejde: {@see PaymentTerms::BANK_ACCOUNT_REQUIRED}
     * je důvod karty, ne chyba. Jedna definice pro skládání karty i pro nástroj, který podmínky ověří dřív, než
     * cokoli zapíše (`SaidPaymentTerms`, #1513).
     *
     * @param  string  $unknownAccount  věta odmítnutí, když účet `$bankAccountId` firma nemá (cizí, neznámý, ne-UUID)
     * @return array{PaymentTerms|null, Rejection|null}
     *
     * @throws Rejection `invalid_due_term`, `bank_account_removed`, `invalid_payload` (účet, který firma nemá)
     */
    public static function terms(PaymentMethod $method, int $dueDays, ?string $bankAccountId, string $unknownAccount = self::UNKNOWN_ACCOUNT): array
    {
        try {
            return [PaymentTerms::resolve($method, $dueDays, $bankAccountId), null];
        } catch (ModelNotFoundException) {
            throw new Rejection(self::CODE, $unknownAccount);
        } catch (Rejection $rejection) {
            return $rejection->reasonCode === PaymentTerms::BANK_ACCOUNT_REQUIRED ? [null, $rejection] : throw $rejection;
        }
    }
}
