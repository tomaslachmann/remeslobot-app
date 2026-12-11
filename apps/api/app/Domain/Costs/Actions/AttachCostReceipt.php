<?php

namespace App\Domain\Costs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\CostLookup;
use App\Domain\Costs\Events\CostReceiptAttached;
use App\Domain\Files\Files;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** Připojí čistou fotku k existujícímu nákladu z věty. Rozdíl z dokladu uloží do události a zachová zapsanou částku. */
final readonly class AttachCostReceipt implements Action, CustomerNever, FreeForUser
{
    public function __construct(
        public string $costId,
        public string $fileId,
        public int $receiptTotal,
        public string $receiptCurrency,
        public ?int $expectedTotal = null,
        public ?string $expectedCurrency = null,
    ) {}

    /** Klíč doložení: zpráva, fotka a náklad. Podle něj oprava částky pozná, že pokyn přišel až v další zprávě. */
    public static function key(string $inputId, string $fileId, string $costId): string
    {
        return InvocationKeys::fromMessage('receipt_attachment', $inputId, $fileId, $costId);
    }

    /** @throws Rejection|ModelNotFoundException */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        if (app(Files::class)->image($context->actor, $this->fileId) === null) {
            throw new Rejection('unsupported_image', 'Tuhle fotku neumím přečíst.');
        }
        // Stejné pořadí při každém pokusu: nejdřív fotka (i při novém nákladu), potom řádek nákladu.
        $linked = CostLookup::lockFile($context, $this->fileId);
        $cost = CostLookup::spoken($context->actor, $this->costId, lock: true);
        if ($cost['file_id'] === $this->fileId) {
            return ['cost_id' => $this->costId, 'already_attached' => true];
        }
        if ($linked !== null || $cost['file_id'] !== null) {
            throw new Rejection('attachment_conflict', 'Fotka nebo náklad už má jinou vazbu.');
        }
        RecordCost::assertValues(null, null, $this->receiptCurrency, $this->receiptTotal, null, null);
        $matches = $cost['total'] === $this->receiptTotal && $cost['currency'] === $this->receiptCurrency;
        $confirmed = $this->expectedTotal === $cost['total'] && $this->expectedCurrency === $cost['currency'];
        if (! $confirmed && (! $matches || $this->expectedTotal !== null || $this->expectedCurrency !== null)) {
            throw new Rejection('amount_changed', 'Zapsaná částka se změnila. Doklad je třeba znovu porovnat.');
        }

        DB::table('costs')->where('id', $this->costId)->update([
            'file_id' => $this->fileId, 'updated_at' => now(), 'version' => DB::raw('version + 1'),
        ]);
        $context->record(CostReceiptAttached::class, $this->costId, [
            'file_id' => $this->fileId, 'previous_total' => $cost['total'], 'previous_currency' => strtolower($cost['currency']),
            'receipt_total' => $this->receiptTotal, 'receipt_currency' => strtolower($this->receiptCurrency),
            'total' => $cost['total'], 'currency' => strtolower($cost['currency']),
        ]);

        return ['cost_id' => $this->costId, 'already_attached' => false];
    }
}
