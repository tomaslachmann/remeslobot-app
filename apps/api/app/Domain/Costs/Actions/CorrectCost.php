<?php

namespace App\Domain\Costs\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\Cost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\Events\CostCorrected;
use App\Domain\Costs\PersonErasure\CostsErasureStep;
use App\Domain\Costs\Receipts\Billing\UnbilledPurchases;
use App\Domain\Documents\Drafts\Sources\BilledCosts;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Opraví už jistý údaj zapsaného nákladu na výslovný pokyn řemeslníka (#1545 částka, popis a datum, #1462 zakázka;
 * zakladatel 25. 11. 2026: „Sama na výslovný pokyn“). Nejasné údaje (`unclear_fields`) doplňuje {@see ClarifyCost}
 * a opravou se neposílají (`unclear_field`), částka podle účtenky je {@see CorrectCostFromReceipt}. Meze údajů jsou
 * {@see RecordCost::assertValues()} a popisu {@see CostOrigin::assertSpokenDescription()}, jedna definice se zápisem.
 *
 * Z fotky přečtené údaje (částku, datum) tu nejde měnit, mění se jen zakázka (účtenka jde na jinou zakázku nebo do
 * režie); popis má jen náklad z věty. Částku nákladu z věty jde opravit i s doloženou fotkou (zakladatel 8. 12. 2026:
 * „Povolit opravu“): náklad se pak může lišit od účtenky a porovnání s dokladem to ukáže (`ReceiptAttachmentFlow::attached`
 * čte rozdíl živě); oprava podle účtenky ({@see CorrectCostFromReceipt}) pak vrátí `amount_changed` a odpojení opravenou
 * částku nechá. Opravit jde jen s verzí, kterou Bára viděla: konflikt verze
 * se kontroluje dřív než pravidla ({@see AggregateVersion::expect()}). Zrušený náklad se neopravuje, nejdřív se obnoví
 * ({@see RestoreCost}). Stejná hodnota není změna: akce ji vynechá a bez změny nic nezapíše.
 *
 * Součty a výpisy čtou náklady dotazem, takže se po opravě přepočítají samy (částka u téže měny, zakázka u zakázky).
 * Přeúčtovaný náklad (#1464) k jiné zakázce ani do režie nejde, stejným pravidlem jako zrušení ({@see BilledCosts}).
 *
 * Volba „jen náklad“ (`cost_only`, #1466) platí pro to, co z nákladu na faktuře není: položky už přeúčtované zůstanou,
 * kde jsou, a nákup, ze kterého nic nezbývá ({@see UnbilledPurchases::left()}), se odmítne. Jde i u účtenky z fotky a
 * řemeslník ji může vzít zpátky; koncept faktury ji kontroluje pod zámkem téhož nákladu (`DraftLineSources`).
 *
 * „Doklad nemám“ (`no_receipt`, #1550) jde jen u nákladu bez dokladu a řemeslník ji může vzít zpátky.
 */
final readonly class CorrectCost implements CustomerNever, ExpectsVersion, FreeForUser, PersonalInput
{
    /** Kódy opravitelných údajů v události a výsledku. */
    public const array FIELDS = ['total', 'description', 'purchased_on', 'job', 'cost_only', 'no_receipt'];

    private const string ON_ISSUED = 'Náklad je přeúčtovaný na vystavené faktuře, k jiné zakázce ani do režie ho přeřadit nejde.';

    private const string IN_DRAFT = 'Náklad je přeúčtovaný v konceptu faktury. Nejdřív ho z konceptu odeber, pak ho jde přeřadit.';

    private const string ALL_ON_ISSUED = 'Nákup je celý přeúčtovaný na vystavené faktuře, nechat ho jen jako náklad nejde.';

    private const string ALL_IN_DRAFT = 'Nákup je celý přeúčtovaný v konceptu faktury. Nejdřív ho z konceptu odeber, pak ho jde nechat jen jako náklad.';

    private const string ALL_SPLIT = 'Nákup je celý přeúčtovaný, část na vystavené faktuře a část v konceptu faktury. Když jeho položky z konceptu odebereš, půjde tahle část nechat jen jako náklad.';

    public function __construct(
        public string $costId,
        public int $expectedVersion,
        public ?int $total = null,
        public ?string $description = null,
        public ?string $purchasedOn = null,
        public ?string $jobId = null,
        public bool $overhead = false,
        public ?bool $costOnly = null,
        public ?bool $noReceipt = null,
    ) {}

    public static function personalInput(): array
    {
        return ['description'];
    }

    /**
     * @throws Rejection kdo není vlastník firmy, rozporný nebo prázdný vstup, nejasný údaj, zrušený náklad, údaj mimo meze,
     *                   přeřazení přeúčtovaného nákladu nebo „jen náklad“ u celého přeúčtovaného ({@see BilledCosts::REJECTION})
     * @throws ConflictException náklad má jinou verzi, než volající viděl
     * @throws ModelNotFoundException cizí nebo neexistující náklad či zakázka (404)
     */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        $this->lockJobFirst();
        $cost = LockedAggregate::find(Cost::class, $this->costId);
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
        if (($changes['no_receipt'] ?? false) === true && $cost->file_id !== null) {
            throw new Rejection('has_receipt', 'U tohohle nákladu doklad už je.');
        }
        $this->assertAllowed($changes, $cost);
        if (array_key_exists('job', $changes)) {
            BilledCosts::refuse($this->costId, self::ON_ISSUED, self::IN_DRAFT);
        }
        if (($changes['cost_only'] ?? false) === true) {
            $this->assertSomethingLeft($cost);
        }
        $total = $changes['total'] ?? null;
        $date = $changes['purchased_on'] ?? null;
        $job = $changes['job'] ?? null;
        $after = [...$stored, ...$changes];
        $textJob = self::textJob($changes, $after);
        RecordCost::assertValues(null, is_string($date) ? $date : null, null, is_int($total) ? $total : null, null, $textJob, is_string($after['description']) ? $after['description'] : null);

        AggregateVersion::advance($cost, $this->expectedVersion);
        DB::table('costs')->where('id', $this->costId)->update([
            ...array_diff_key($changes, ['job' => true]), ...(array_key_exists('job', $changes) ? ['job_id' => $job] : []), 'updated_at' => now(),
        ]);
        $context->record(CostCorrected::class, $this->costId, [
            'fields' => array_keys($changes),
            'previous_total' => $cost->total, 'total' => $after['total'],
            'currency' => $cost->currency === null ? null : strtolower($cost->currency),
            'previous_job_id' => $cost->job_id, 'job_id' => $after['job'],
            'cost_only' => $after['cost_only'],
            'no_receipt' => $after['no_receipt'],
        ]);

        return ['cost_id' => $this->costId, 'unchanged' => false, 'fields' => array_keys($changes), 'version' => $this->expectedVersion + 1];
    }

    /**
     * Zákazníka a zakázku, kterou oprava ověří ({@see self::textJob()}), zamkne dřív než náklad: člověk → zakázka →
     * náklad, stejné pořadí jako výmaz člověka ({@see CostsErasureStep}), takže na sebe nečekají křížem (#1569).
     * Náklad proto čte napřed bez zámku; co se mezi čtením a zámkem změní, zachytí verze pod zámkem.
     *
     * Poslaný popis k zakázce vymazaného odmítne `person_erased` už tady, dřív než konflikt verze: souběžný výmaz verzi
     * nákladu zvedne, a po konfliktu by popis zůstal ve vstupu příkazu (#1570). Ostatní odmítnutí si drží pořadí
     * z {@see self::handle()}.
     *
     * @throws ConflictException zakázka mezitím přešla na jiného zákazníka
     * @throws ModelNotFoundException
     * @throws Rejection zákazník zakázky je vymazaný
     */
    private function lockJobFirst(): void
    {
        $stored = self::stored(AggregateLookup::find(Cost::class, $this->costId));
        $changes = array_filter($this->sent(), fn (mixed $value, string $field): bool => $value !== $stored[$field], ARRAY_FILTER_USE_BOTH);
        $after = [...$stored, ...$changes];
        $job = $this->description === null ? self::textJob($changes, $after) : $after['job'];
        if (is_string($job) && Job::query()->whereKey($job)->exists()) {
            $this->description === null ? JobCustomer::share($job) : JobCustomer::shareForText($job);
        }
    }

    /**
     * Zakázka, kterou oprava ověří: jen když se mění ona nebo popis. Popis k zakázce vymazaného zákazníka nepřibude
     * opravou ani přeřazením (#1569).
     *
     * @param  array<string, string|int|bool|null>  $changes
     * @param  array<string, string|int|bool|null>  $after
     */
    private static function textJob(array $changes, array $after): ?string
    {
        return array_intersect_key($changes, ['job' => true, 'description' => true]) !== [] && is_string($after['job']) ? $after['job'] : null;
    }

    /**
     * „Jen náklad“ u nákupu, ze kterého nic nezbývá, se odmítne; důvod řekne, kde všude přeúčtovaný je.
     *
     * @throws Rejection {@see BilledCosts::REJECTION}
     */
    private function assertSomethingLeft(Cost $cost): void
    {
        $billed = BilledCosts::lines([$this->costId]);
        if (UnbilledPurchases::left($cost, $billed) !== null) {
            return;
        }
        $split = count(array_unique(array_column($billed, 'issued'))) > 1;
        BilledCosts::refuse($this->costId, $split ? self::ALL_SPLIT : self::ALL_ON_ISSUED, $split ? self::ALL_SPLIT : self::ALL_IN_DRAFT);
    }

    /**
     * Poslané údaje podle {@see self::FIELDS}; `job` je ID zakázky, nebo `null` u režie.
     *
     * @return array<string, string|int|bool|null>
     */
    private function sent(): array
    {
        $values = array_filter([
            'total' => $this->total, 'description' => $this->description === null ? null : trim($this->description), 'purchased_on' => $this->purchasedOn, 'cost_only' => $this->costOnly, 'no_receipt' => $this->noReceipt,
        ], fn (mixed $value): bool => $value !== null);

        return $this->jobId !== null || $this->overhead ? [...$values, 'job' => $this->overhead ? null : strtolower((string) $this->jobId)] : $values;
    }

    /**
     * Uložené hodnoty v tvaru, v jakém je akce ukládá ({@see self::sent()}).
     *
     * @return array{total: ?int, description: ?string, purchased_on: ?string, job: ?string, cost_only: bool, no_receipt: bool}
     */
    private static function stored(Cost $cost): array
    {
        return ['total' => $cost->total, 'description' => $cost->description, 'purchased_on' => $cost->purchased_on, 'job' => $cost->job_id, 'cost_only' => $cost->cost_only, 'no_receipt' => $cost->no_receipt];
    }

    /**
     * @param  array<string, string|int|bool|null>  $changes
     *
     * @throws Rejection
     */
    private function assertAllowed(array $changes, Cost $cost): void
    {
        if ($cost->origin === CostOrigin::ReceiptPhoto) {
            $read = array_values(array_diff(array_keys($changes), ['job', 'cost_only', 'no_receipt']));
            if ($read !== []) {
                throw new Rejection('read_from_receipt', 'Údaje přečtené z fotky se tu nemění ('.implode(', ', $read).'). Částku podle účtenky použij samostatným pokynem, zakázku jde přeřadit.');
            }

            return;
        }
        if (array_key_exists('description', $changes)) {
            CostOrigin::assertSpokenDescription(is_string($changes['description']) ? $changes['description'] : null);
        }
    }
}
