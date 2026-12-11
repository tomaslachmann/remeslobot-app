<?php

namespace App\Domain\Costs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\Events\CostClarified;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Upřesní náklad (#504): doplní údaje, které čtení účtenky nechalo nejasné (`unclear_fields`), podle toho, co
 * řekl řemeslník. Údaje dává model ve struktuře; akce je validuje stejnými mezemi jako zápis ({@see RecordCost})
 * a mění jen nejasné údaje: přečtený údaj se tu nepřepíše. Zakázka je buď vybraná, nebo režie (`overhead`).
 * Jistý údaj se stejnou hodnotou, jaká na nákladu je, není změna (orchestrátor v #1664: Bára ho vidí v paměti
 * nástrojů a posílá ho s nejasnými): akce ho vynechá a nejasné doplní; jinou hodnotu jistého údaje odmítne.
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
        if (! Str::isUuid($this->costId)) {
            throw new ModelNotFoundException('Náklad nebyl nalezen.');
        }
        // Zrušený náklad (#1544) se neupřesňuje: nejdřív by se musel obnovit.
        $cost = DB::table('costs')->where('id', $this->costId)->whereNull('cancelled_at')->lockForUpdate()->first(['supplier', 'purchased_on', 'total', 'vat_amount', 'currency', 'job_id', 'unclear_fields'])
            ?? throw new ModelNotFoundException('Náklad nebyl nalezen.');
        /** @var list<string> $unclear */
        $unclear = json_decode(is_string($cost->unclear_fields) ? $cost->unclear_fields : '[]', true, flags: JSON_THROW_ON_ERROR);
        $sent = $this->values();
        if ($sent === []) {
            throw new Rejection('nothing_to_clarify', 'Pošli aspoň jeden nejasný údaj.', ['unclear' => $unclear]);
        }
        // Rozporný vstup se odmítne dřív, než se vynechají stejné hodnoty: jinak by u jisté režie prošel jako beze změny.
        if ($this->jobId !== null && $this->overhead) {
            throw new Rejection('invalid_job', 'Zakázka je buď vybraná, nebo režie.');
        }
        // Hodnoty v tvaru, v jakém je akce ukládá ({@see values()}): stejná hodnota jistého údaje není změna.
        $stored = ['supplier' => $cost->supplier, 'purchased_on' => $cost->purchased_on, 'total' => $cost->total, 'currency' => $cost->currency, 'job' => $cost->job_id];
        $values = array_filter($sent, fn (mixed $value, string $key): bool => in_array($key, $unclear, true) || $value !== $stored[$key], ARRAY_FILTER_USE_BOTH);
        $settled = array_diff(array_keys($values), $unclear);
        if ($settled !== []) {
            throw new Rejection('not_unclear', 'Tyhle údaje nejsou nejasné a upřesnit nejdou: '.implode(', ', $settled).'. Pošli znovu jen nejasné ('.implode(', ', $unclear).'), ostatní null.', ['unclear' => $unclear]);
        }
        if ($values === []) {
            return ['cost_id' => $this->costId, 'unclear' => $unclear, 'unchanged' => true];
        }
        $this->validate($values, is_int($cost->vat_amount) ? $cost->vat_amount : null);

        $columns = [...array_diff_key($values, ['job' => true]), ...(array_key_exists('job', $values) ? ['job_id' => $values['job']] : [])];
        $remaining = array_values(array_diff($unclear, array_keys($values)));
        DB::table('costs')->where('id', $this->costId)->update([...$columns, 'unclear_fields' => json_encode($remaining), 'updated_at' => now(), 'version' => DB::raw('version + 1')]);
        $job = array_key_exists('job', $values) ? $values['job'] : $cost->job_id;
        $total = $values['total'] ?? $cost->total;
        $currency = $values['currency'] ?? $cost->currency;
        $context->record(CostClarified::class, $this->costId, [
            'job_id' => is_string($job) ? $job : null, 'total' => is_int($total) ? $total : null,
            'currency' => is_string($currency) ? strtolower($currency) : null, 'needs_clarification' => $remaining !== [],
            'fields' => array_keys($values),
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
        $total = $values['total'] ?? null;
        RecordCost::assertValues($string('supplier'), $string('purchased_on'), $string('currency'), is_int($total) ? $total : null, $vat, $string('job'));
    }
}
