<?php

namespace App\Domain\Costs\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\Cost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\Events\CostCorrected;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Opraví už jistý údaj zapsaného nákladu na výslovný pokyn řemeslníka (#1545 částka, popis a datum, #1462 zakázka;
 * zakladatel 25. 11. 2026: „Sama na výslovný pokyn“). Nejasné údaje (`unclear_fields`) doplňuje {@see ClarifyCost}
 * a opravou se neposílají (`unclear_field`), částka podle účtenky je {@see CorrectCostFromReceipt}. Meze údajů jsou
 * {@see RecordCost::assertValues()} a popisu {@see CostOrigin::assertSpokenDescription()}, jedna definice se zápisem.
 *
 * Z fotky přečtené údaje (částku, datum) tu nejde měnit, mění se jen zakázka (účtenka jde na jinou zakázku nebo do
 * režie); popis má jen náklad z věty. Částka nákladu s doloženou fotkou se nemění: porovnání s dokladem i odpojení
 * (`amount_changed`) stojí na částce, která byla při doložení; řemeslník fotku odpojí a doloží znovu (návrh
 * implementace, zakladatel o tom nerozhodoval). Opravit jde jen s verzí, kterou Bára viděla: konflikt verze
 * se kontroluje dřív než pravidla ({@see AggregateVersion::expect()}). Zrušený náklad se neopravuje, nejdřív se obnoví
 * ({@see RestoreCost}). Stejná hodnota není změna: akce ji vynechá a bez změny nic nezapíše.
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
        public int $expectedVersion,
        public ?int $total = null,
        public ?string $description = null,
        public ?string $purchasedOn = null,
        public ?string $jobId = null,
        public bool $overhead = false,
    ) {}

    /**
     * @throws Rejection kdo není vlastník firmy, rozporný nebo prázdný vstup, nejasný údaj, zrušený náklad, údaj mimo meze
     * @throws ConflictException náklad má jinou verzi, než volající viděl
     * @throws ModelNotFoundException cizí nebo neexistující náklad či zakázka (404)
     */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        $cost = Str::isUuid($this->costId) ? Cost::query()->lockForUpdate()->find($this->costId) : null;
        $cost ?? throw new ModelNotFoundException('Náklad nebyl nalezen.');
        AggregateVersion::expect($cost, $this->expectedVersion);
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
        $unclear = array_values(array_intersect(array_keys($sent), $cost->unclear_fields));
        if ($unclear !== []) {
            throw new Rejection('unclear_field', 'Tyhle údaje jsou nejasné a opravou se neposílají: '.implode(', ', $unclear).'. Doplň je upřesněním nákladu.', ['unclear' => $cost->unclear_fields]);
        }
        $stored = self::stored($cost);
        $changes = array_filter($sent, fn (mixed $value, string $field): bool => $value !== $stored[$field], ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            return ['cost_id' => $this->costId, 'unchanged' => true, 'version' => $cost->version];
        }
        $this->assertAllowed($changes, $cost);
        $total = $changes['total'] ?? null;
        $date = $changes['purchased_on'] ?? null;
        $job = $changes['job'] ?? null;
        RecordCost::assertValues(null, is_string($date) ? $date : null, null, is_int($total) ? $total : null, null, is_string($job) ? $job : null);

        AggregateVersion::advance($cost, $this->expectedVersion);
        DB::table('costs')->where('id', $this->costId)->update([
            ...array_diff_key($changes, ['job' => true]), ...(array_key_exists('job', $changes) ? ['job_id' => $job] : []), 'updated_at' => now(),
        ]);
        $after = [...$stored, ...$changes];
        $context->record(CostCorrected::class, $this->costId, [
            'fields' => array_keys($changes),
            'previous_total' => $cost->total, 'total' => $after['total'],
            'currency' => $cost->currency === null ? null : strtolower($cost->currency),
            'previous_job_id' => $cost->job_id, 'job_id' => $after['job'],
        ]);

        return ['cost_id' => $this->costId, 'unchanged' => false, 'fields' => array_keys($changes), 'version' => $this->expectedVersion + 1];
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
     * @return array{total: ?int, description: ?string, purchased_on: ?string, job: ?string}
     */
    private static function stored(Cost $cost): array
    {
        return ['total' => $cost->total, 'description' => $cost->description, 'purchased_on' => $cost->purchased_on, 'job' => $cost->job_id];
    }

    /**
     * @param  array<string, string|int|null>  $changes
     *
     * @throws Rejection
     */
    private function assertAllowed(array $changes, Cost $cost): void
    {
        if ($cost->origin === CostOrigin::ReceiptPhoto) {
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
