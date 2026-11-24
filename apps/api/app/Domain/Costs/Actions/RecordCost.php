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
use App\Domain\Company\Membership;
use App\Domain\Costs\CostLookup;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\Events\CostRecorded;
use App\Domain\Files\StoredFiles;
use App\Domain\Jobs\Job;
use App\Support\Database\TransactionLock;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Zapíše náklad firmy: účtenku přečtenou z fotky (#504) nebo náklad z věty bez dokladu (#1460). Údaje
 * přišly ve strukturovaném výstupu modelu; akce je jen validuje (tvar, meze, zakázka a soubor téže
 * firmy), nic nečte z textu ani nepočítá. Účtenka není doklad řemeslníka: nemá číslo z řady.
 *
 * Co je nejasné, je v `$unclear` a odpovídající údaj je prázdný; „zakázka“ nejasná znamená, že se
 * Bára zeptá. Zakázka prázdná a jasná je režie (zakladatel 23. 11. 2026, #505: účtenka bez zakázky).
 *
 * V rozhovoru s řemeslníkem ho parťák zapíše rovnou. Zápis nic neposílá ven.
 * Při čtení účtenky platí stávající ochrana #504.
 */
final readonly class RecordCost implements Action, CustomerNever, FreeForUser
{
    /** Údaje, na které se Bára může doptat; stejné kódy vrací čtení účtenky. */
    public const array CLARIFIABLE = ['supplier', 'purchased_on', 'total', 'currency', 'job'];

    private const int SUPPLIER_LIMIT = 200;

    public const int DESCRIPTION_LIMIT = 200;

    /** @phpstan-ignore property.uninitializedReadonly (Zápis z fotky zachovává původní tvar vstupu kvůli idempotenci.) */
    public string $description;

    /** Největší částka v nejmenší jednotce měny: bezpečné celé číslo v JSON i v mobilu, stejně jako `PriceListItem::MAX_PRICE` a CHECK `costs_amounts_check`. */
    public const int MAX_AMOUNT = 9007199254740991;

    /**
     * @param  list<string>  $unclear  kódy z {@see self::CLARIFIABLE}
     */
    public function __construct(
        public CostOrigin $origin,
        public ?string $fileId,
        public ?string $jobId,
        public ?string $supplier,
        public ?string $purchasedOn,
        public ?int $total,
        public ?string $currency,
        public ?int $vatAmount,
        public array $unclear,
        ?string $description = null,
    ) {
        if ($description !== null) {
            $this->description = $description;
        }
    }

    /**
     * @throws Rejection
     * @throws ModelNotFoundException cizí nebo neexistující zakázka či soubor (404)
     */
    public function handle(ActionContext $context): array
    {
        $description = isset($this->description) ? trim($this->description) : null;
        $purchasedOn = $this->purchasedOn;
        if ($this->origin === CostOrigin::Spoken) {
            $this->assertSpoken($context, $description);
            $purchasedOn ??= (string) Company::current()->today();
        } else {
            CompanyRoles::requireOwner($context);
            $this->assertUnclear();
        }
        $supplier = $this->supplier === null ? null : trim($this->supplier);
        self::assertValues($supplier, $purchasedOn, $this->currency, $this->total, $this->vatAmount, $this->jobId);
        if ($this->origin->requiresFile() && $this->fileId === null) {
            throw new Rejection('receipt_without_file', 'Účtenka z fotky potřebuje fotku.');
        }
        if ($this->fileId !== null) {
            $this->assertNewFile($context, $this->fileId);
        }

        $id = (string) Str::uuid7();
        DB::table('costs')->insert([
            'id' => $id, 'company_id' => $context->companyId(), 'origin' => $this->origin->value, 'file_id' => $this->fileId, 'job_id' => $this->jobId,
            'supplier' => $supplier, 'description' => $description, 'purchased_on' => $purchasedOn,
            'total' => $this->total, 'currency' => $this->currency, 'vat_amount' => $this->vatAmount,
            'unclear_fields' => json_encode($this->unclear), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $context->record(CostRecorded::class, $id, [
            'origin' => $this->origin->value, 'job_id' => $this->jobId, 'file_id' => $this->fileId, 'total' => $this->total,
            'currency' => $this->currency === null ? null : strtolower($this->currency), 'vat_amount' => $this->vatAmount, 'needs_clarification' => $this->unclear !== [],
        ]);

        return ['cost_id' => $id, 'unclear' => $this->unclear];
    }

    /**
     * Údaje z výslovného pokynu, který má před zápisem určitou částku, měnu a zakázku.
     *
     * @throws Rejection
     */
    private function assertSpoken(ActionContext $context, ?string $description): void
    {
        $actor = $context->actor;
        if (! $actor->actsForUser() || $actor->id === null || Membership::activeFor($actor->id) === null) {
            throw new Rejection('user_required', 'Náklad z věty se zapisuje za uživatele téhle firmy.');
        }
        if ($this->fileId !== null || $this->vatAmount !== null || $this->unclear !== []) {
            throw new Rejection('invalid_spoken_cost', 'Náklad z věty se zapisuje bez fotky, DPH a nejasných údajů.');
        }
        if ($this->jobId === null || $this->total === null || $this->currency === null) {
            throw new Rejection('unclear_spoken_cost', 'Nejdřív se zeptej na nejasnou zakázku, částku nebo měnu.');
        }
        if ($description === null || $description === '' || mb_strlen($description) > self::DESCRIPTION_LIMIT) {
            throw new Rejection('invalid_description', 'Krátce popiš náklad podle slov řemeslníka (nejvýš '.self::DESCRIPTION_LIMIT.' znaků).');
        }
    }

    /**
     * Nejasný údaj je prázdný a prázdný údaj je nejasný; jen zakázka smí být prázdná i jasná (režie).
     *
     * @throws Rejection
     */
    private function assertUnclear(): void
    {
        if (array_values(array_unique($this->unclear)) !== $this->unclear || array_diff($this->unclear, self::CLARIFIABLE) !== []) {
            throw new Rejection('invalid_unclear', 'Nejasné údaje musí být různé kódy ze seznamu.', ['fields' => self::CLARIFIABLE]);
        }
        $values = ['supplier' => $this->supplier, 'purchased_on' => $this->purchasedOn, 'total' => $this->total, 'currency' => $this->currency];
        foreach ($values as $field => $value) {
            if (($value === null) !== in_array($field, $this->unclear, true)) {
                throw new Rejection('invalid_unclear', "Údaj `{$field}` je buď vyplněný, nebo nejasný.");
            }
        }
        if ($this->jobId !== null && in_array('job', $this->unclear, true)) {
            throw new Rejection('invalid_unclear', 'Zakázka je buď vybraná, nebo nejasná.');
        }
    }

    /**
     * Meze údajů nákladu pro zápis i upřesnění ({@see ClarifyCost}): stejné kódy a texty odmítnutí na jednom místě.
     * `null` znamená „údaj se nezapisuje“; zakázka musí být ve firmě z kontextu.
     *
     * @throws Rejection
     * @throws ModelNotFoundException cizí nebo neexistující zakázka (404)
     */
    public static function assertValues(?string $supplier, ?string $purchasedOn, ?string $currency, ?int $total, ?int $vatAmount, ?string $jobId): void
    {
        if (! self::acceptsSupplier($supplier)) {
            throw new Rejection('invalid_supplier', 'Dodavatel potřebuje název s písmenem nebo číslicí, nejvýš na '.self::SUPPLIER_LIMIT.' znaků.');
        }
        if (! self::acceptsDate($purchasedOn, Company::current()->today())) {
            throw new Rejection('invalid_date', 'Datum nákupu musí být platný den ve tvaru RRRR-MM-DD a nejpozději dnes.');
        }
        if (! self::acceptsCurrency($currency)) {
            throw new Rejection('invalid_currency', 'Měna musí být třípísmenný kód ISO 4217.');
        }
        if (! self::acceptsAmounts($total, $vatAmount)) {
            throw new Rejection('invalid_amount', 'Částka musí být kladná a DPH nesmí být vyšší než celková částka.');
        }
        if ($jobId !== null) {
            AggregateLookup::shared(Job::class, $jobId);
        }
    }

    /** Kontrola struktury, ne porozumění: aspoň jedno písmeno nebo číslice, nejvýš {@see self::SUPPLIER_LIMIT} znaků. */
    public static function acceptsSupplier(?string $supplier): bool
    {
        return $supplier === null || (preg_match('/[\p{L}\p{N}]/u', $supplier) === 1 && mb_strlen($supplier) <= self::SUPPLIER_LIMIT);
    }

    /** Platný den `Y-m-d`, nejpozději dnešek firmy: nákup v budoucnu je špatně přečtené datum. */
    public static function acceptsDate(?string $date, LocalDate $today): bool
    {
        if ($date === null) {
            return true;
        }
        try {
            return LocalDate::fromString($date)->compare($today) <= 0;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** Strukturovaný identifikátor: třípísmenný kód ISO 4217 velkými písmeny. */
    public static function acceptsCurrency(?string $currency): bool
    {
        return $currency === null || preg_match('/\A[A-Z]{3}\z/', $currency) === 1;
    }

    /**
     * Částka je kladná a nejvýš {@see self::MAX_AMOUNT} (nulová účtenka je skoro jistě špatné čtení),
     * DPH není záporná ani vyšší než částka (stejně jako `costs_amounts_check`).
     */
    public static function acceptsAmounts(?int $total, ?int $vatAmount): bool
    {
        return ($total === null || ($total > 0 && $total <= self::MAX_AMOUNT))
            && ($vatAmount === null || ($vatAmount >= 0 && $vatAmount <= ($total ?? self::MAX_AMOUNT)));
    }

    /**
     * Soubor téže firmy, ke kterému ještě náklad není; zámek drží souběžné přečtení téže fotky.
     *
     * @throws Rejection
     * @throws ModelNotFoundException
     */
    private function assertNewFile(ActionContext $context, string $fileId): void
    {
        if (! StoredFiles::exists($fileId)) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }
        TransactionLock::acquire('cost_file', "{$context->companyId()}:{$fileId}");
        $existing = CostLookup::ofFile($context->actor, $fileId);
        if ($existing !== null) {
            throw new Rejection('cost_exists', 'K téhle fotce už náklad je.', ['cost_id' => $existing]);
        }
    }
}
