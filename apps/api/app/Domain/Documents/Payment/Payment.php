<?php

namespace App\Domain\Documents\Payment;

use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Billing\ActiveAllocations;
use App\Domain\Documents\Document;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Platba (CONTEXT: Platba; ADR 0004, #52) jen ke čtení: zapisují ji {@see RecordManualPayment} a {@see ReversePayment}
 * přímo do tabulky a zapsanou platbu nezmění ani nesmaže nikdo (trigger `payment_immutable`), jen ji storno označí.
 * Model nic nezapisuje (`$guarded = ['*']`). K dokladům patří přes `payment_allocations`. Co je stornovaná platba,
 * říká {@see self::whereReversed()}; stejnou definici ({@see ActiveAllocations}) mají součty zaplaceného.
 *
 * @property string $id
 * @property string $company_id
 * @property string $source `manual` (řekl řemeslník), `bank` (z banky)
 * @property int $amount v haléřích
 * @property string $currency
 * @property string $paid_on den platby, `Y-m-d`
 * @property string|null $told_by kdo řekl, že dostal zaplaceno (ruční platba)
 * @property Carbon|null $told_at
 * @property Carbon|null $reversed_at kdy byla platba stornována; `null` = platí
 * @property string|null $reversed_by
 */
final class Payment extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'told_at' => 'immutable_datetime', 'reversed_at' => 'immutable_datetime'];
    }

    /**
     * Jediné místo v modelu, co je platná a co stornovaná platba: stornovaná má `reversed_at`, platná ne.
     *
     * @param  Builder<Payment>  $payments
     * @return Builder<Payment>
     */
    public static function whereReversed(Builder $payments, bool $reversed): Builder
    {
        return $reversed ? $payments->whereNotNull('reversed_at') : $payments->whereNull('reversed_at');
    }

    /**
     * Alokace plateb `$paymentIds` na doklady (`payment_id`, `document_id`, `amount`), seřazené podle dokladu.
     *
     * @param  list<string>  $paymentIds
     * @return Collection<int, object{payment_id: string, document_id: string, amount: int}>
     */
    public static function allocationsOf(array $paymentIds): Collection
    {
        /** @var Collection<int, object{payment_id: string, document_id: string, amount: int}> $allocations */
        $allocations = DB::table('payment_allocations')->whereIn('payment_id', $paymentIds)->orderBy('document_id')->get(['payment_id', 'document_id', 'amount']);

        return $allocations;
    }

    /**
     * ID plateb, které šly na doklady z dotazu `$documents` (podle alokací), jako poddotaz.
     *
     * @param  Builder<Document>  $documents
     */
    public static function idsAllocatedTo(Builder $documents): QueryBuilder
    {
        return DB::table('payment_allocations')->whereIn('document_id', $documents->select('id'))->select('payment_id');
    }
}
