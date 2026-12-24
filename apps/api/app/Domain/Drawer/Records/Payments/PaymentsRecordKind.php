<?php

namespace App\Domain\Drawer\Records\Payments;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Billing\ActiveAllocations;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\Payment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Drawer\Records\CarriesMoney;
use App\Domain\Drawer\Records\Documents\DocumentFilter;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\KeptFromAssistant;
use App\Domain\Drawer\Records\OwnerOnly;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use WeakMap;

/**
 * Druh záznamu `payments` (#850): platby (CONTEXT: Platba), které řemeslník zapsal ({@see RecordManualPayment})
 * a případně stornoval. Platba se nemaže ani nemění, jen stornuje, proto výpis ukazuje i stornované se stavem
 * `reversed`; do zaplaceného na faktuře se nepočítají ({@see InvoicesRecordKind}); stornovanou definuje {@see Payment::whereReversed()}, tu samou mají součty v {@see ActiveAllocations}. Filtruje se podle zákazníka, zakázky
 * a faktury (doklad, na který platba šla), období dne platby a stavu storna. Hledá se podle dokladu, na který šla
 * ({@see DocumentFilter::matching()}: jméno zákazníka, odběratel ze snímku, číslo dokladu).
 * Řádek i detail jsou z platby a jejích alokací ({@see PaymentFacts}); nic se nepočítá znovu. Částky jdou modelu
 * ve tvaru k vyslovení ({@see SpokenAmount}, #2059), ne v haléřích.
 *
 * Platby jen vlastník (zakladatel 9. 11. 2026: „Finance jen majitel“, {@see OwnerOnly}); `excluded()` je pojistka.
 * TODO(#1527): platby z banky a párování, až zdroj `bank` bude zapisovat. TODO(#596): člen s právem na peníze.
 *
 * Platba na doklad vymazaného zákazníka se Báře nenabízí jako faktura ({@see KeptFromAssistant}, #297).
 *
 * @implements KeptFromAssistant<Payment>
 * @implements RecordKind<Payment>
 */
final readonly class PaymentsRecordKind implements CarriesMoney, KeptFromAssistant, OwnerOnly, RecordKind
{
    public const string NAME = 'payments';

    private const string DOCUMENT = 'document_id';

    private const string STATE = 'state';

    private const string ACTIVE = 'active';

    private const string REVERSED = 'reversed';

    /**
     * Fakta plateb, které vrátil dotaz ze {@see source()}, načtená naráz pro celou stránku.
     *
     * @var WeakMap<Payment, PaymentFacts>
     */
    private WeakMap $facts;

    public function __construct()
    {
        $this->facts = new WeakMap;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'money';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema([
            FilterSchema::PERSON => FilterSchema::reference('Zákazník, jehož platby chceš (i bez zakázky).'),
            FilterSchema::JOB => FilterSchema::reference('Zakázka, jejíž platby chceš.'),
            self::DOCUMENT => FilterSchema::reference('Doklad (faktura), na který platba šla.'),
            ...FilterSchema::period('Den, kdy byla platba zaplacena'),
            self::STATE => FilterSchema::oneOf([self::ACTIVE, self::REVERSED], 'Stav platby: active platí (počítá se do zaplaceného), reversed stornovaná (nepočítá se, zůstává jako stopa).'),
        ]);
    }

    public function source(Actor $actor): Builder
    {
        return Payment::query()->afterQuery(function (Collection $result) use ($actor): void {
            /** @var list<Payment> $payments */
            $payments = array_values($result->all());
            $facts = PaymentFacts::load($payments, namesErased: $actor->kind !== ActorKind::Assistant);
            foreach ($payments as $payment) {
                $this->facts[$payment] = $facts[$payment->id] ?? new PaymentFacts([]);
            }
        });
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        $found = $this->filtered($records->whereIn('id', Payment::idsAllocatedTo(DocumentFilter::matching(Document::query(), $text))), $query)->orderByDesc('paid_on')->orderByDesc('id');

        return $query->top($found, fn (Payment $payment) => $this->row($payment));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return $query->page($this->filtered($records, $query), fn (Payment $payment) => $this->row($payment), 'paid_on');
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        $payment = $records->find($address->id);
        if ($payment === null) {
            return null;
        }
        $timezone = Company::current()->timezone;

        return [
            'address' => $address->toString(),
            'amount' => SpokenAmount::of($payment->amount, $payment->currency),
            'paid_on' => $payment->paid_on,
            'source' => $payment->source,
            'told_at' => $payment->told_at === null ? null : IsoTimeRange::instantIn($payment->told_at, $timezone),
            'reversed' => $payment->reversed_at !== null,
            'reversed_at' => $payment->reversed_at === null ? null : IsoTimeRange::instantIn($payment->reversed_at, $timezone),
            'invoices' => array_map(fn (array $document) => [
                'invoice' => (new RecordAddress(InvoicesRecordKind::NAME, $document['id']))->toString(),
                'number' => $document['number'],
                'allocated' => SpokenAmount::of($document['amount'], $payment->currency),
                'job' => $document['job_id'] === null ? null : (new RecordAddress(JobsRecordKind::NAME, $document['job_id']))->toString(),
                'customer' => (new RecordAddress(PeopleRecordKind::NAME, $document['customer_id']))->toString(),
            ], $this->factsOf($payment)->documents),
        ];
    }

    public function rowOf(Model $record): RecordRow
    {
        return $this->row($record);
    }

    public function measures(): array
    {
        return [];
    }

    /** Bez plateb na doklady vymazaných ({@see DocumentFilter::offered()}), kromě plateb na doklad jmenovaný číslem. */
    public function offered(Builder $records, ?TextQuery $named): Builder
    {
        $kept = Document::query()->whereNotIn('id', DocumentFilter::offered(Document::query(), $named)->select('id'));

        return $records->whereNotIn('id', Payment::idsAllocatedTo($kept));
    }

    /** Pojistka za {@see OwnerOnly}: kdo není vlastník, nedostane žádnou platbu, ani kdyby registr odmítnutí minul. */
    public function excluded(Builder $query, Actor $actor): Builder
    {
        return CompanyRoles::ownerActs($actor) ? $query : $query->whereKey([]);
    }

    /**
     * @param  Builder<Payment>  $records
     * @return Builder<Payment>
     */
    private function filtered(Builder $records, RecordQuery $query): Builder
    {
        $document = $query->filter(self::DOCUMENT);
        if ($query->personId() !== null || is_string($query->filter(FilterSchema::JOB)) || is_string($document)) {
            $documents = DocumentFilter::apply(Document::query(), $query);
            $records->whereIn('id', Payment::idsAllocatedTo(is_string($document) ? $documents->whereKey($document) : $documents));
        }
        $state = $query->filter(self::STATE);
        if ($state === self::ACTIVE || $state === self::REVERSED) {
            Payment::whereReversed($records, $state === self::REVERSED);
        }
        [$from, $until] = $query->period(Company::current()->timezone);
        // Den platby je den bez času: meze dotazu jsou dny v pásmu firmy, `$until` je už začátek dne po konci.
        if ($from !== null) {
            $records->where('paid_on', '>=', $from->setTimezone(Company::current()->timezone->name)->toDateString());
        }
        if ($until !== null) {
            $records->where('paid_on', '<', $until->setTimezone(Company::current()->timezone->name)->toDateString());
        }

        return $records;
    }

    /** „Platba 1 000 Kč“, pod ní doklad, odběratel, zdroj a storno („faktura 2026000001, Jan Novák, ručně zapsaná“). */
    private function row(Payment $payment): RecordRow
    {
        $documents = $this->factsOf($payment)->documents;
        $subtitle = [
            ...array_map(fn (array $document) => trim("faktura {$document['number']}, {$document['buyer']}", ' ,'), $documents),
            $payment->source === 'manual' ? 'ručně zapsaná' : 'z banky',
            ...($payment->reversed_at === null ? [] : ['stornovaná']),
        ];

        return new RecordRow(
            new RecordAddress(self::NAME, $payment->id),
            'Platba '.SpokenAmount::of($payment->amount, $payment->currency),
            implode(', ', $subtitle),
            CarbonImmutable::parse($payment->paid_on, Company::current()->timezone->name),
            $payment->reversed_at === null ? self::ACTIVE : self::REVERSED,
        );
    }

    private function factsOf(Payment $payment): PaymentFacts
    {
        return $this->facts[$payment] ?? throw new LogicException("Platba {$payment->id} nepřišla z dotazu druhu, fakta nejsou načtená.");
    }
}
