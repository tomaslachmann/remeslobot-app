<?php

namespace App\Domain\Costs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\CostLookup;
use App\Domain\Costs\Events\CostReceiptLinesRecorded;
use App\Domain\Costs\Receipts\Lines\ReceiptLines;
use App\Domain\Costs\Receipts\Lines\ReceiptLinesReading;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Uloží položky účtenky pod nákladem (#1463): kandidátní řádky z fotky, která je u nákladu (zapsaná účtenka i doklad
 * u nákladu z věty). Náklad, jeho součet ani verzi nemění; položky jsou podklad pro přeúčtování. Každá položka dostane
 * stabilní `id`. Položky téže fotky u téhož nákladu se ukládají jednou: opakování vrátí ty uložené.
 *
 * @phpstan-import-type ReceiptLine from ReceiptLinesReading
 */
final readonly class RecordReceiptLines implements Action, CustomerNever, FreeForUser
{
    /** @param list<ReceiptLine> $lines položky ověřené {@see ReceiptLinesReading} */
    public function __construct(
        public string $costId,
        public string $fileId,
        public array $lines,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        if ($this->lines === [] || count($this->lines) > ReceiptLinesReading::MAX_LINES) {
            throw new Rejection('invalid_receipt_lines', 'Účtenka potřebuje aspoň jednu položku a nejvýš '.ReceiptLinesReading::MAX_LINES.'.');
        }
        // Stejné pořadí zámků jako při doložení, odpojení a opravě: nejdřív fotka, potom řádek nákladu. Fotka je u jednoho nákladu.
        if (CostLookup::lockFile($context, $this->fileId) !== $this->costId) {
            throw new Rejection('receipt_lines_unavailable', 'Fotka není u tohoto nákladu.');
        }
        if (DB::table('costs')->where('id', $this->costId)->lockForUpdate()->value('cancelled_at') !== null) {
            throw new Rejection('cost_cancelled', 'Náklad je zrušený.');
        }
        $stored = array_column(ReceiptLines::stored($this->costId, $this->fileId), 'id');
        if ($stored !== []) {
            return ['cost_id' => $this->costId, 'line_ids' => $stored, 'already_recorded' => true];
        }

        $rows = array_map(fn (array $line): array => [
            'id' => (string) Str::uuid7(), 'company_id' => $context->companyId(), 'cost_id' => $this->costId, 'file_id' => $this->fileId,
            'position' => $line['position'], 'name' => $line['name'], 'quantity' => $line['quantity'], 'unit' => $line['unit'],
            'unit_price' => $line['unit_price'], 'total' => $line['total'], 'unclear_fields' => json_encode($line['unclear']), 'created_at' => now(),
        ], $this->lines);
        DB::table('cost_receipt_lines')->insert($rows);
        $ids = array_column($rows, 'id');
        $context->record(CostReceiptLinesRecorded::class, $this->costId, ['file_id' => $this->fileId, 'line_ids' => $ids]);

        return ['cost_id' => $this->costId, 'line_ids' => $ids, 'already_recorded' => false];
    }
}
