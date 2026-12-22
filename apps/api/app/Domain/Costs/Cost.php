<?php

namespace App\Domain\Costs;

use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Drawer\Records\Measure;
use App\Domain\Jobs\Finances\JobWorkBalance;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Náklad firmy (CONTEXT: Náklad) pro čtení v šuplíku (#1543): výpis, součty a hledání. Zapisují ho jen akce
 * v `Costs\Actions` ({@see RecordCost} a další) přes `Actions::run`; model nikdo neukládá. Náklad bez zakázky je
 * režie, prázdný údaj je v `unclear_fields` a `needs_clarification` z toho odvodí databáze.
 *
 * @property string $id
 * @property string $company_id
 * @property string|null $job_id
 * @property string|null $file_id
 * @property CostOrigin $origin
 * @property string|null $supplier
 * @property string|null $description
 * @property string|null $purchased_on
 * @property int|null $total
 * @property string|null $currency
 * @property int|null $vat_amount
 * @property string|null $cancelled_at
 * @property bool $cost_only řemeslník řekl „jen náklad“, zákazníkovi se nepřeúčtuje (#1466)
 * @property bool $no_receipt řemeslník řekl, že k nákladu doklad nemá (#1550)
 * @property int $version posouvá výslovně každá akce, která řádek mění (ADR 0038)
 * @property list<string> $unclear_fields
 * @property bool $needs_clarification
 * @property CarbonImmutable $created_at
 * @property-read Job|null $job
 */
final class Cost extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'costs';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'origin' => CostOrigin::class,
            'unclear_fields' => 'array',
            'needs_clarification' => 'boolean',
            'cost_only' => 'boolean',
            'no_receipt' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * Zakázka nákladu; `null` u režie.
     *
     * @return BelongsTo<Job, $this>
     */
    public function job(): BelongsTo
    {
        return $this->belongsTo(Job::class);
    }

    /**
     * Částka nákladu, jak vstupuje do součtu: celková, nebo u plátce DPH základ bez DPH (celková minus zapsané DPH).
     * Jediná definice pro {@see CostTotals} i pro řádek nákladu v šuplíku; volat jen s jistou částkou ({@see amountKnown()}).
     */
    public function baseAmount(bool $withoutVat): int
    {
        return (int) $this->total - ($withoutVat ? (int) $this->vat_amount : 0);
    }

    /**
     * Částka, kterou náklad vstupuje do „zbývá na práci“ zakázky ({@see JobWorkBalance}): ve stejném základu a jen v CZK;
     * `null`, když do výpočtu nevstoupí (režie, nejasná částka nebo měna, jiná měna než CZK).
     */
    public function workBalanceAmount(bool $withoutVat): ?int
    {
        return $this->job_id === null || ! $this->amountKnown() || $this->currency !== Measure::CZK ? null : $this->baseAmount($withoutVat);
    }

    /** Náklad je bez dokladu a řemeslník řekl, že doklad nemá (#1550). Doložený náklad to neříká, i kdyby značka zůstala. */
    public function receiptUnavailable(): bool
    {
        return $this->no_receipt && $this->file_id === null;
    }

    /** Má náklad jistou částku i měnu, takže smí do součtu? */
    public function amountKnown(): bool
    {
        return $this->total !== null && $this->currency !== null;
    }
}
