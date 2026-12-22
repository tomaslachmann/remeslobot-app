<?php

namespace App\Domain\Costs\Receipts\Lines;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\Actions\RecordReceiptLines;
use App\Domain\Costs\CostLookup;
use App\Domain\Costs\Receipts\ReceiptReader;
use App\Domain\Costs\Receipts\Receipts;
use App\Domain\Files\Files;
use App\Domain\Units\Quantity\Quantity;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/**
 * Položky účtenky pro přeúčtování (#1463): při výslovné práci s položkami je přečte model ({@see ReceiptReader::lines()}),
 * kód je ověří ({@see ReceiptLinesReading}) a uloží pod nákladem ({@see RecordReceiptLines}). Platí pro zapsanou účtenku
 * z fotky (#504) i pro doklad dodatečně připojený k nákladu z věty (#1461): obojí je fotka u nákladu.
 *
 * Fotka se na položky čte jednou: když už podklad pod nákladem je, vrátí ho bez dalšího čtení. Náklad ani jeho
 * součet se nemění. Co dál s položkami (koncept faktury), řeší #1464 a #1465.
 *
 * @phpstan-import-type ReceiptLine from ReceiptLinesReading
 * @phpstan-import-type ReceiptCost from Receipts
 *
 * @phpstan-type StoredLine array{id: string, position: int, name: ?string, quantity: ?string, unit: ?string, unit_price: ?int, total: ?int, unclear: list<string>}
 * @phpstan-type LinesOutcome array{status: string, cost_id?: string, cost?: ReceiptCost, lines?: list<StoredLine>, invocation_id?: string}
 */
final readonly class ReceiptLines
{
    /** Hodnota `mode` nástroje `read_receipt`, která chce položky účtenky. */
    public const string MODE = 'lines';

    public const string LINES = 'lines';

    /** Fotka účtenka je, ale položky na ní model nepřečetl: nic se neuložilo. */
    public const string NO_LINES = 'no_lines';

    /** Fotka není u žádného nákladu: nejdřív ji zapsat nebo doložit. */
    public const string NOT_RECORDED = 'not_recorded';

    public function __construct(private Files $files, private Actions $actions, private ReceiptReader $reader, private Receipts $receipts) {}

    /**
     * Položky účtenky z fotky `$fileId`, která je u nákladu; bez uloženého podkladu je přečte a uloží. Kde náklad je,
     * nese výsledek i jeho zapsané údaje ({@see Receipts::cost()}) jako ostatní výsledky nákladů, ať čtení dopadne jakkoli.
     *
     * @return LinesOutcome
     *
     * @throws ModelNotFoundException cizí, neexistující nebo nečistý soubor (404)
     */
    public function read(Actor $actor, string $fileId): array
    {
        $company = $actor->companyId ?? throw new LogicException('Účtenku čte jen firemní aktér.');
        if (! CompanyContext::run($company, fn (): bool => CompanyRoles::ownerActs($actor))) {
            return ['status' => Receipts::OWNER_REQUIRED];
        }
        $costId = CompanyContext::run($company, fn (): ?string => CostLookup::ofFile($actor, $fileId));
        if ($costId === null) {
            return ['status' => self::NOT_RECORDED];
        }
        if (CompanyContext::run($company, fn (): bool => CostLookup::cancelled($actor, $costId))) {
            return $this->withCost($actor, Receipts::COST_CANCELLED, $costId);
        }
        if (CompanyContext::run($company, fn (): array => self::stored($costId, $fileId)) !== []) {
            return $this->outcome($actor, $company, $costId, $fileId);
        }
        $photo = $this->files->image($actor, $fileId);
        if ($photo === null) {
            return $this->withCost($actor, Receipts::UNSUPPORTED_IMAGE, $costId);
        }
        $reading = CompanyContext::actingFor($company, fn (): ?ReceiptLinesReading => $this->reader->lines($photo));
        if ($reading === null) {
            return $this->withCost($actor, Receipts::UNREADABLE, $costId);
        }
        if ($reading->lines === []) {
            return $this->withCost($actor, self::NO_LINES, $costId);
        }
        // Bez idempotenčního klíče: vstup je odpověď modelu a ta se při dalším čtení liší. Jednou uložit drží zámek fotky
        // a kontrola uložených položek v akci, takže souběžné čtení vrátí ty první.
        $result = $this->actions->run($actor, new RecordReceiptLines($costId, $fileId, $reading->lines));
        if (! $result->ok()) {
            // Mezitím se náklad zrušil nebo se od něj fotka odpojila: platí aktuální stav fotky.
            return $result->rejectionCode('') === 'cost_cancelled' ? $this->withCost($actor, Receipts::COST_CANCELLED, $costId) : ['status' => self::NOT_RECORDED];
        }

        return [...$this->outcome($actor, $company, $costId, $fileId), ...Receipts::invocation($result)];
    }

    /** @return LinesOutcome */
    private function outcome(Actor $actor, string $company, string $costId, string $fileId): array
    {
        return [...$this->withCost($actor, self::LINES, $costId), 'lines' => CompanyContext::run($company, fn (): array => self::stored($costId, $fileId))];
    }

    /** @return LinesOutcome */
    private function withCost(Actor $actor, string $status, string $costId): array
    {
        return ['status' => $status, 'cost_id' => $costId, 'cost' => $this->receipts->cost($actor, $costId)];
    }

    /**
     * ID položky číslo `$position` (pořadí na účtence) z dokladu, který náklad `$costId` má teď, ve firmě z kontextu;
     * `null`, když náklad doklad nemá nebo takovou položku ne (#1465). Model položku vybírá číslem, ID drží server.
     */
    public static function idAt(string $costId, int $position): ?string
    {
        $id = self::ofCurrentReceipt()->where('cost_receipt_lines.cost_id', $costId)->where('cost_receipt_lines.position', $position)->value('cost_receipt_lines.id');

        return is_string($id) ? $id : null;
    }

    /**
     * Uložené položky fotky `$fileId` u nákladu `$costId` v pořadí na účtence, ve firmě z kontextu.
     *
     * @return list<StoredLine>
     */
    public static function stored(string $costId, string $fileId): array
    {
        return array_values(DB::table('cost_receipt_lines')->where('cost_id', $costId)->where('file_id', $fileId)->orderBy('position')
            ->get(['id', 'position', 'name', 'quantity', 'unit', 'unit_price', 'total', 'unclear_fields'])->map(self::line(...))->all());
    }

    /**
     * Uložené položky dokladů, které náklady `$costIds` mají teď, podle ID nákladu a v pořadí na účtence, jedním dotazem
     * (export, #1621); náklad bez položek chybí. Ve firmě z kontextu.
     *
     * @param  list<string>  $costIds
     * @return array<string, list<StoredLine>>
     */
    public static function ofCosts(array $costIds): array
    {
        $lines = [];
        foreach ($costIds === [] ? [] : self::ofCurrentReceipt()->whereIn('cost_receipt_lines.cost_id', $costIds)->orderBy('cost_receipt_lines.position')->get('cost_receipt_lines.*') as $row) {
            $lines[is_string($row->cost_id) ? $row->cost_id : ''][] = self::line($row);
        }

        return $lines;
    }

    /** Položky jen z dokladu, který jejich náklad má teď: po výměně fotky ty z předchozí neplatí. */
    private static function ofCurrentReceipt(): Builder
    {
        return DB::table('cost_receipt_lines')->join('costs', fn (JoinClause $join) => $join->on('costs.id', '=', 'cost_receipt_lines.cost_id')->on('costs.file_id', '=', 'cost_receipt_lines.file_id'));
    }

    /** @return StoredLine */
    private static function line(stdClass $row): array
    {
        return [
            'id' => is_string($row->id) ? $row->id : '', 'position' => is_int($row->position) ? $row->position : 0,
            'name' => is_string($row->name) ? $row->name : null,
            'quantity' => is_string($row->quantity) ? Quantity::fromDecimal($row->quantity)->decimal() : null,
            'unit' => is_string($row->unit) ? $row->unit : null,
            'unit_price' => is_int($row->unit_price) ? $row->unit_price : null,
            'total' => is_int($row->total) ? $row->total : null,
            'unclear' => array_values(array_filter((array) json_decode(is_string($row->unclear_fields) ? $row->unclear_fields : '[]', true), is_string(...))),
        ];
    }
}
