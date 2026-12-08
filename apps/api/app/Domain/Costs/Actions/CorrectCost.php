<?php

namespace App\Domain\Costs\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\Events\CostCorrected;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Opraví už jistý údaj zapsaného nákladu na výslovný pokyn řemeslníka (#1545 částka, popis a datum, #1462 zakázka;
 * zakladatel 25. 11. 2026: „Sama na výslovný pokyn“). Doplnění nejasného zůstává u {@see ClarifyCost}, částka podle
 * účtenky u {@see CorrectCostFromReceipt}. Meze údajů jsou {@see RecordCost::assertValues()} a popisu
 * {@see CostOrigin::assertSpokenDescription()}, jedna definice se zápisem.
 *
 * Z fotky přečtené údaje (částku, datum) tu nejde měnit, mění se jen zakázka (účtenka jde na jinou zakázku nebo do
 * režie); popis má jen náklad z věty. Částka nákladu s doloženou fotkou se nemění: porovnání s dokladem i odpojení
 * (`amount_changed`) stojí na částce, která byla při doložení. Řemeslník fotku odpojí a doloží znovu.
 * Zrušený náklad se neopravuje, nejdřív se obnoví ({@see RestoreCost}). Opravit jde jen s verzí, kterou Bára viděla
 * (konflikt verze). Stejná hodnota není změna: akce ji vynechá a bez změny nic nezapíše.
 *
 * Součty a výpisy čtou náklady dotazem, takže se po opravě přepočítají samy (částka u téže měny, zakázka u zakázky).
 * TODO(#1464): náklad přeúčtovaný na vystaveném dokladu odmítnout; vazba nákladu na řádek dokladu zatím není.
 */
final readonly class CorrectCost implements CustomerNever, ExpectsVersion, FreeForUser
{
    /** Kódy opravitelných údajů v události a výsledku. */
    public const array FIELDS = ['total', 'description', 'purchased_on', 'job'];

    public function __construct(
        public string $costId,
        public ?int $expectedVersion,
        public ?int $total = null,
        public ?string $description = null,
        public ?string $purchasedOn = null,
        public ?string $jobId = null,
        public bool $overhead = false,
    ) {}

    /**
     * @throws Rejection kdo není vlastník firmy, rozporný nebo prázdný vstup, zrušený náklad, údaj mimo meze
     * @throws ConflictException náklad má jinou verzi, než volající viděl
     * @throws ModelNotFoundException cizí nebo neexistující náklad či zakázka (404)
     */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        if (! Str::isUuid($this->costId)) {
            throw new ModelNotFoundException('Náklad nebyl nalezen.');
        }
        /** @var object{origin: string, file_id: ?string, job_id: ?string, description: ?string, purchased_on: ?string, total: ?int, currency: ?string, cancelled_at: ?string, version: int} $cost */
        $cost = DB::table('costs')->where('id', $this->costId)->lockForUpdate()->first(['origin', 'file_id', 'job_id', 'description', 'purchased_on', 'total', 'currency', 'cancelled_at', 'version'])
            ?? throw new ModelNotFoundException('Náklad nebyl nalezen.');
        if ($cost->cancelled_at !== null) {
            throw new Rejection('cost_cancelled', 'Zrušený náklad se neopravuje, nejdřív ho obnov.');
        }
        if ($this->jobId !== null && $this->overhead) {
            throw new Rejection('invalid_job', 'Zakázka je buď vybraná, nebo režie.');
        }
        $sent = $this->sent();
        if ($sent === []) {
            throw new Rejection('nothing_to_correct', 'Pošli aspoň jeden opravený údaj: '.implode(', ', self::FIELDS).'.');
        }
        if ($cost->version !== $this->expectedVersion) {
            throw new ConflictException('Náklad se mezitím změnil.');
        }
        $changes = array_filter($sent, fn (mixed $value, string $field): bool => $value !== self::stored($cost)[$field], ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            return ['cost_id' => $this->costId, 'unchanged' => true, 'version' => $cost->version];
        }
        $this->assertAllowed($changes, $cost);
        $total = $changes['total'] ?? null;
        $date = $changes['purchased_on'] ?? null;
        RecordCost::assertValues(null, is_string($date) ? $date : null, null, is_int($total) ? $total : null, null, is_string($changes['job'] ?? null) ? $changes['job'] : null);

        DB::table('costs')->where('id', $this->costId)->update([
            ...array_diff_key($changes, ['job' => true]), ...(array_key_exists('job', $changes) ? ['job_id' => $changes['job']] : []), 'updated_at' => now(),
        ]);
        $after = [...self::stored($cost), ...$changes];
        $context->record(CostCorrected::class, $this->costId, [
            'fields' => array_keys($changes),
            'previous_total' => $cost->total, 'total' => $after['total'],
            'currency' => is_string($cost->currency) ? strtolower($cost->currency) : null,
            'previous_purchased_on' => $cost->purchased_on, 'purchased_on' => $after['purchased_on'],
            'previous_job_id' => $cost->job_id, 'job_id' => $after['job'],
        ]);

        return ['cost_id' => $this->costId, 'unchanged' => false, 'fields' => array_keys($changes), 'version' => $cost->version + 1];
    }

    /**
     * Poslané údaje podle {@see self::FIELDS}; `job` je ID zakázky, nebo `null` u režie.
     *
     * @return array<string, string|int|null>
     */
    private function sent(): array
    {
        $values = array_filter([
            'total' => $this->total, 'description' => $this->description === null ? null : trim($this->description), 'purchased_on' => $this->purchasedOn,
        ], fn (mixed $value): bool => $value !== null);

        return $this->jobId !== null || $this->overhead ? [...$values, 'job' => $this->overhead ? null : strtolower((string) $this->jobId)] : $values;
    }

    /**
     * Uložené hodnoty v tvaru, v jakém je akce ukládá ({@see self::sent()}).
     *
     * @param  object{origin: string, file_id: ?string, job_id: ?string, description: ?string, purchased_on: ?string, total: ?int, currency: ?string, cancelled_at: ?string, version: int}  $cost
     * @return array{total: ?int, description: ?string, purchased_on: ?string, job: ?string}
     */
    private static function stored(object $cost): array
    {
        return ['total' => $cost->total, 'description' => $cost->description, 'purchased_on' => $cost->purchased_on, 'job' => $cost->job_id];
    }

    /**
     * @param  array<string, string|int|null>  $changes
     * @param  object{origin: string, file_id: ?string, job_id: ?string, description: ?string, purchased_on: ?string, total: ?int, currency: ?string, cancelled_at: ?string, version: int}  $cost
     *
     * @throws Rejection
     */
    private function assertAllowed(array $changes, object $cost): void
    {
        if ($cost->origin === CostOrigin::ReceiptPhoto->value) {
            $read = array_values(array_diff(array_keys($changes), ['job']));
            if ($read !== []) {
                throw new Rejection('read_from_receipt', 'Údaje přečtené z fotky se tu nemění ('.implode(', ', $read).'). Částku podle účtenky použij samostatným pokynem, zakázku jde přeřadit.');
            }

            return;
        }
        if (array_key_exists('total', $changes) && $cost->file_id !== null) {
            throw new Rejection('receipt_attached', 'K nákladu je doložená fotka. Nejdřív ji odpoj, potom jde částku opravit.');
        }
        if (array_key_exists('description', $changes)) {
            CostOrigin::assertSpokenDescription(is_string($changes['description']) ? $changes['description'] : null);
        }
    }
}
