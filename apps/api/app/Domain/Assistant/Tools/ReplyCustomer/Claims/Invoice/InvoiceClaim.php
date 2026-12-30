<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\AboutRecordedJob;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ExplainsLostSupport;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\KnownToCustomer;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Story\Sources\SentMessageSource;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Rooms\Outbound\TemplateAreas\InvoiceFacts\InInvoiceFactsArea;
use App\Support\Time\SpokenTime;
use Illuminate\Support\Str;

/**
 * Tvrzení `invoice` (#1919): Bára zákazníkovi řekne částku a splatnost jeho vystavené faktury, u zakázky i bez
 * zakázky. Oporu dá jen vystavený doklad zákazníka místnosti ({@see ScriptContent::$personId}) podle
 * {@see CustomerDocuments::of()}, firma je vždy z tahu; cizí doklad oporu nedá. Částku k úhradě, měnu a splatnost
 * bere kód z platebních údajů zapečetěného dokladu ({@see IssuedPayment}, týž zdroj jako zpráva o vystavené faktuře,
 * QR a ISDOC), stav úhrady a zbytek z {@see DocumentBilling::balances()}; nic se tu nepočítá.
 *
 * Doklad bez vlastní úhrady (stav `none`: koncept, dobropis) oporu nedá. Aby na „kolik mám zaplatit“ nezazněla celá
 * částka, když už něco přišlo, fráze k částce a splatnosti přidá zbytek ze zůstatku (review #1923 B1, L2): po části
 * úhrady nebo dobropisu „zbývá doplatit X“, u uhrazené, celé dobropisované i přeplacené faktury „doplatit už nic
 * nezbývá“. Bez úhrady jen částka a splatnost, tedy jediná částka. Celková částka a zbytek se nepletou (zakladatel
 * 17. 12. 2026 k „zbývá doplatit 16 860 Kč se splatností 28. prosince, k úhradě zbývá 12 860 Kč“: „Ano, opravit
 * v tomto PR (Doporučeno)“, #635). Fráze je celá samostatná věta z kódu i s podmětem a číslem dokladu („Faktura
 * 2026000013 je na …“): úvod modelu „zbývá doplatit {claim:1}“ vydával celkovou částku za zbytek (živá zkouška #2099,
 * rozhodl orchestrátor), proto okolní text modelu význam částek měnit nemá. Položky dokladu říká sousední tvrzení
 * `invoice_lines`.
 *
 * Bez opory tah nekončí: Bára dostane radu zjistit doklady nástrojem. Rada je pro neznámý i cizí doklad stejná, o cizím
 * nic neprozradí. Třída rizika jako u nabídky (`quote`) a ceny (`price`): zakladatel 7. 11. 2026: „Bez ceny a termínu
 * sama (Recommended)“. Na rozdíl od nich má tvrzení vlastní úzkou oblast ({@see InInvoiceFactsArea}), ne oblast peněz:
 * zakladatel 11. 12. 2026 (#1930) k částce a splatnosti faktury: „Rovnou sama, jako dohoda (Doporučeno)“ a „Vlastní
 * úzká dohoda o fakturách (Doporučeno)“. Odpověď s fakturou odejde sama, když dohoda o samostatnosti povolí tuhle
 * oblast (nová firma ji má výchozí), jinak jde na kartu. Oporu dá každá vystavená faktura zákazníka, i ta, o které mu
 * zpráva zatím neodešla: je to jeho doklad (okraj rozhodl orchestrátor, #1930). Faktura, kterou zákazník už dostal a na
 * které se zbytek k úhradě nezměnil, je známý údaj ({@see known()}, #1990): o odpovědi pak dohoda ani třída nerozhoduje.
 *
 * Zpráva, která na odeslání čeká nebo se posílá znovu, s částkou, která se mezitím změnila (platba, storno platby,
 * dobropis), neodejde (#2448, zakladatel 25. 12. 2026: „Stejně jako u nabídky (Doporučeno)“). Doklad je neměnný, proto se
 * u tvrzení pamatuje jen zbytek ({@see stated()}).
 */
final readonly class InvoiceClaim implements AboutRecordedJob, ConfirmUntilGranted, ExplainsLostSupport, GuidesRetry, InInvoiceFactsArea, KnownToCustomer
{
    public const string NAME = 'invoice';

    public const string UNKNOWN = 'Tenhle doklad u tohoto zákazníka neznám nebo nemá vlastní úhradu, nic neodešlo. Jeho faktury zjisti přes get_job_details u zakázky nebo přes list_documents_without_job.';

    /** TODO(#746): text pro model bez evalu. */
    public const string OUTDATED = 'Částka v té zprávě už neplatí: na faktuře se mezitím změnilo, kolik zbývá zaplatit.';

    public function name(): string
    {
        return self::NAME;
    }

    public function idKey(): string
    {
        return 'invoice_id';
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            $this->idKey() => ['type' => 'string', 'description' => 'id vystavené faktury tohoto zákazníka. Za {claim:n} doplní kód celou větu i s číslem faktury a tečkou, třeba „Faktura 2026000013 je na 8 470 Kč, splatná 5. prosince.“, a když už se platilo, i kolik zbývá doplatit. {claim:n} dej do textu jako samostatnou větu, ne doprostřed své. Částky, datum ani slova zbývá, doplatit či celkem kolem něj nepiš, jen pozdrav a případně další větu, třeba „Dobrý den. {claim:1}“'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $billed = $this->billed($claim, $script);
        if ($billed === null) {
            return null;
        }
        [$payment, $state, $outstanding, $id] = $billed;

        return [
            'id' => $id,
            'number' => $payment->documentNumber,
            'state' => $state->value,
            'total' => SpokenAmount::of($payment->payable, $payment->currency),
            'outstanding' => SpokenAmount::of($outstanding, $payment->currency),
            'due_date' => (string) $payment->dueDate,
        ];
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $billed = $this->billed($claim, $script);
        if ($billed === null) {
            return null;
        }
        [$payment, , $outstanding] = $billed;
        $sentence = 'Faktura '.$payment->documentNumber.' je na '.SpokenAmount::of($payment->payable, $payment->currency)
            .', splatná '.SpokenTime::date($payment->dueDate);

        return $sentence.match (true) {
            $outstanding <= 0 => '; doplatit už nic nezbývá',
            $outstanding < $payment->payable => '; zbývá doplatit '.SpokenAmount::of($outstanding, $payment->currency),
            default => '',
        }.'.';
    }

    /**
     * Zákazník fakturu dostal: zpráva s ní mu odešla, stejný krok „odesláno“ jako v příběhu dokladu ({@see SentMessageSource}).
     * Vystavená faktura, o které mu zpráva zatím neodešla, známá není (zakladatel 13. 12. 2026: „Zopakuje sama“ jen pro to,
     * co zákazník už dostal). Známý je doklad, ne stav úhrad: faktura je neměnná, doklad a platby jsou dvě odpovědnosti
     * (zakladatel). Jakmile se zbytek k úhradě liší od částky dokladu (úhrada, dobropis), fráze nese údaj, který
     * zákazník nedostal, a odpověď jde cestou dohod jako dřív (review #2030 S1, rozhodl orchestrátor).
     */
    public function known(array $claim, array $support): bool
    {
        $document = self::received($support);

        return $document !== null
            && DocumentBilling::balances([$document], Company::current()->today())[$document->id]['outstanding'] === IssuedPayment::of($document)->payable;
    }

    /**
     * Doklad z opory (`id`), když ho zákazník dostal: zpráva s ním mu odešla ({@see SentMessageSource}); jinak `null`.
     * Jediné místo té podmínky i pro položky dokladu (`invoice_lines`).
     *
     * @param  array<string, mixed>  $support
     */
    public static function received(array $support): ?Document
    {
        $id = $support['id'] ?? null;
        $document = is_string($id) ? Document::query()->whereKey($id)->first() : null;

        return $document === null || app(SentMessageSource::class)->steps($document) === [] ? null : $document;
    }

    public function retryAdvice(array $claim, ScriptContent $script): string
    {
        return self::UNKNOWN;
    }

    /** Zbytek k úhradě; `null`, když nic nezbývá: přeplatek i přesná úhrada znějí stejně ({@see phrase()}). */
    public function stated(array $support): array
    {
        return ['outstanding' => $support['state'] === BillingState::Paid->value ? null : $support['outstanding']];
    }

    public function stillStated(array $stated, array $support): bool
    {
        return $stated === $this->stated($support);
    }

    public function lostSupport(array $claim, ScriptContent $script): ?string
    {
        return $this->billed($claim, $script) === null ? null : self::OUTDATED;
    }

    public function jobId(array $claim): ?string
    {
        $id = $claim[$this->idKey()] ?? null;

        return is_string($id) ? $this->jobIds([strtolower($id)])[strtolower($id)] ?? null : null;
    }

    public function jobIds(array $ids): array
    {
        return Document::query()->whereKey($ids)->get(['id', 'job_id'])->mapWithKeys(fn (Document $document): array => $document->job_id === null ? [] : [$document->id => $document->job_id])->all();
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Bez opory nikdy nekončí: rada {@see retryAdvice()} má přednost. */
    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }

    /**
     * Platební údaje, stav úhrady, zbytek v haléřích a id vystaveného dokladu zákazníka místnosti s vlastní úhradou;
     * jinak `null`. Koncept odmítne stav úhrady `none` stejně jako dobropis, filtr stavu dokladu by byl navíc
     * (mutace review #1923). Čte ve firmě z kontextu volajícího.
     *
     * @param  array<string, mixed>  $claim
     * @return array{IssuedPayment, BillingState, int, string}|null
     */
    private function billed(array $claim, ScriptContent $script): ?array
    {
        $id = $claim['invoice_id'] ?? null;
        if (! is_string($id) || ! Str::isUuid($id) || $script->personId === null) {
            return null;
        }
        $document = CustomerDocuments::of(Document::query()->whereKey(strtolower($id)), $script->personId)->first();
        $balance = $document === null ? null : DocumentBilling::balances([$document], Company::current()->today())[$document->id];
        if ($document === null || $balance === null || $balance['state'] === BillingState::None) {
            return null;
        }

        return [IssuedPayment::of($document), $balance['state'], $balance['outstanding'], $document->id];
    }
}
