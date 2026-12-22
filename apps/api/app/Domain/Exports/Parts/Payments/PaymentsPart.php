<?php

namespace App\Domain\Exports\Parts\Payments;

use App\Domain\Actions\Actor;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Payment\Payment;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Collection;

/**
 * Platby firmy s doklady, na které šly (#1622), `payments.json`. Stornovaná platba tu je taky, pozná se podle
 * `reversed_at`; do zaplaceného se nepočítá. `number` je tištěné číslo dokladu, pod kterým je v archivu ve složce
 * `documents/`; doklad, jehož číslo nejde přečíst, ho má prázdné a platbu to nezdrží.
 *
 * Platba nenese údaje zákazníka (ty má doklad ve vlastním snímku, který výmaz člověka nemění, #296), jen jméno člena
 * firmy, který ji zapsal nebo stornoval.
 */
final readonly class PaymentsPart implements ExportPart
{
    /**
     * Druhy záznamů Šuplíku v adresách. Jména jsou tu jako data, ne přes třídy druhů z cizí domény (#538); že každé
     * z nich Šuplík zná, hlídá test části.
     */
    private const string PAYMENTS = 'payments';

    private const string INVOICES = 'invoices';

    public function name(): string
    {
        return 'payments';
    }

    public function title(): string
    {
        return 'Platby';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $archive->addText('payments.json', (new RecordsFile($system))->add(
            fn () => Payment::query(),
            function (Collection $payments, Timezone $timezone): array {
                // Alokace, čísla dokladů i jména členů se čtou jednou na dávku, ne dotazem na platbu.
                $allocations = Payment::allocationsOf(array_values($payments->map(fn (Payment $payment) => $payment->id)->all()))->groupBy('payment_id');
                $numbers = Document::query()->whereIn('id', $allocations->flatten()->pluck('document_id')->unique()->values()->all())->get()
                    ->mapWithKeys(fn (Document $document) => [$document->id => ExportArchive::attempt(fn () => IssuedPayment::numberOf($document))]);
                $members = TradesmanProfile::accountNames(array_values(array_unique(array_filter([...$payments->pluck('told_by')->all(), ...$payments->pluck('reversed_by')->all()], is_string(...)))));

                return array_values($payments->map(fn (Payment $payment) => [
                    'address' => RecordsFile::address(self::PAYMENTS, $payment->id),
                    'source' => $payment->source,
                    'amount' => $payment->amount,
                    'currency' => $payment->currency,
                    'paid_on' => $payment->paid_on,
                    'documents' => array_values(array_map(fn (object $allocation) => [
                        'document' => RecordsFile::address(self::INVOICES, $allocation->document_id),
                        'number' => $numbers->get($allocation->document_id),
                        'amount' => (int) $allocation->amount,
                    ], $allocations->get($payment->id)?->all() ?? [])),
                    'member' => $members[(string) $payment->told_by] ?? null,
                    'told_at' => RecordsFile::instant($payment->told_at, $timezone),
                    'reversed_at' => RecordsFile::instant($payment->reversed_at, $timezone),
                    'reversed_by_member' => $members[(string) $payment->reversed_by] ?? null,
                    'created_at' => RecordsFile::instant($payment->created_at, $timezone),
                ])->all());
            },
        )->json());
    }
}
