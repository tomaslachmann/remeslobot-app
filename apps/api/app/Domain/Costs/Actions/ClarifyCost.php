<?php

namespace App\Domain\Costs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\Events\CostClarified;
use App\Domain\Jobs\Job;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Upřesní náklad (#504): doplní údaje, které čtení účtenky nechalo nejasné (`unclear_fields`), podle toho, co
 * řekl řemeslník. Údaje dává model ve struktuře; akce je validuje stejnými mezemi jako zápis ({@see RecordCost})
 * a mění jen nejasné údaje: přečtený údaj se tu nepřepíše. Zakázka je buď vybraná, nebo režie (`overhead`).
 *
 * Práva i třída rizika jako u zápisu: jen za vlastníka, parťák v rozhovoru s řemeslníkem rovnou, zákazník nikdy.
 */
final readonly class ClarifyCost implements Action, CustomerNever, FreeForUser
{
    public function __construct(
        public string $costId,
        public ?string $supplier = null,
        public ?string $purchasedOn = null,
        public ?int $total = null,
        public ?string $currency = null,
        public ?string $jobId = null,
        public bool $overhead = false,
    ) {}

    /**
     * @throws Rejection
     * @throws ModelNotFoundException cizí nebo neexistující náklad či zakázka (404)
     */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        $cost = DB::table('costs')->where('id', $this->costId)->lockForUpdate()->first(['total', 'vat_amount', 'currency', 'job_id', 'unclear_fields'])
            ?? throw new ModelNotFoundException('Náklad nebyl nalezen.');
        /** @var list<string> $unclear */
        $unclear = json_decode(is_string($cost->unclear_fields) ? $cost->unclear_fields : '[]', true, flags: JSON_THROW_ON_ERROR);
        $values = $this->values();
        if ($values === []) {
            throw new Rejection('nothing_to_clarify', 'Pošli aspoň jeden nejasný údaj.', ['unclear' => $unclear]);
        }
        $settled = array_diff(array_keys($values), $unclear);
        if ($settled !== []) {
            throw new Rejection('not_unclear', 'Tyhle údaje nejsou nejasné a upřesnit nejdou: '.implode(', ', $settled).'. Pošli znovu jen nejasné ('.implode(', ', $unclear).'), ostatní null.', ['unclear' => $unclear]);
        }
        $this->validate($values, is_int($cost->vat_amount) ? $cost->vat_amount : null);

        $columns = [...array_diff_key($values, ['job' => true]), ...(array_key_exists('job', $values) ? ['job_id' => $values['job']] : [])];
        $remaining = array_values(array_diff($unclear, array_keys($values)));
        DB::table('costs')->where('id', $this->costId)->update([...$columns, 'unclear_fields' => json_encode($remaining), 'updated_at' => now()]);
        $job = array_key_exists('job', $values) ? $values['job'] : $cost->job_id;
        $total = $values['total'] ?? $cost->total;
        $currency = $values['currency'] ?? $cost->currency;
        $context->record(CostClarified::class, $this->costId, [
            'job_id' => is_string($job) ? $job : null, 'total' => is_int($total) ? $total : null,
            'currency' => is_string($currency) ? strtolower($currency) : null, 'needs_clarification' => $remaining !== [],
        ]);

        return ['cost_id' => $this->costId, 'unclear' => $remaining];
    }

    /**
     * Poslané údaje podle kódů z {@see RecordCost::CLARIFIABLE}; `job` je ID zakázky, nebo `null` u režie.
     *
     * @return array<string, string|int|null>
     */
    private function values(): array
    {
        $supplier = $this->supplier === null ? null : trim($this->supplier);
        $values = array_filter(['supplier' => $supplier, 'purchased_on' => $this->purchasedOn, 'total' => $this->total, 'currency' => $this->currency], fn (mixed $value): bool => $value !== null);

        return $this->jobId !== null || $this->overhead ? [...$values, 'job' => $this->overhead ? null : strtolower((string) $this->jobId)] : $values;
    }

    /**
     * @param  array<string, string|int|null>  $values
     *
     * @throws Rejection
     * @throws ModelNotFoundException
     */
    private function validate(array $values, ?int $vat): void
    {
        $string = fn (string $key): ?string => is_string($values[$key] ?? null) ? $values[$key] : null;
        if ($this->jobId !== null && $this->overhead) {
            throw new Rejection('invalid_job', 'Zakázka je buď vybraná, nebo režie.');
        }
        if (! RecordCost::acceptsSupplier($string('supplier'))) {
            throw new Rejection('invalid_supplier', 'Dodavatel potřebuje název s písmenem nebo číslicí.');
        }
        if (! RecordCost::acceptsDate($string('purchased_on'), Company::current()->today())) {
            throw new Rejection('invalid_date', 'Datum nákupu musí být platný den ve tvaru RRRR-MM-DD a nejpozději dnes.');
        }
        if (! RecordCost::acceptsCurrency($string('currency'))) {
            throw new Rejection('invalid_currency', 'Měna musí být třípísmenný kód ISO 4217.');
        }
        $total = $values['total'] ?? null;
        if (is_int($total) && ! RecordCost::acceptsAmounts($total, $vat)) {
            throw new Rejection('invalid_amount', 'Částka musí být kladná a nesmí být nižší než DPH na účtence.');
        }
        $job = $string('job');
        if ($job !== null) {
            AggregateLookup::shared(Job::class, $job);
        }
    }
}
