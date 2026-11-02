<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use Illuminate\Support\Facades\DB;

/**
 * Zapíše výsledek kontroly virů k obsahu (`clean`, `infected`, `failed`). Konečný výsledek
 * (`clean`, `infected`) už nic nepřepíše; zavirovaný obsah navíc hlídá trigger. Vrátí soubory,
 * které obsah používají, aby šlo upozornit řemeslníka.
 */
final readonly class RecordScanResult implements Action
{
    public function __construct(public string $objectId, public string $status, public ?string $signature = null) {}

    public function handle(ActionContext $context): array
    {
        $updated = DB::table('file_objects')->where('id', $this->objectId)->whereIn('scan_status', ['pending', 'failed'])
            ->update(['scan_status' => $this->status, 'scan_signature' => $this->signature, 'scanned_at' => now(), 'updated_at' => now()]);

        return [
            'updated' => $updated === 1,
            'file_ids' => DB::table('files')->where('object_id', $this->objectId)->orderBy('id')->pluck('id')->all(),
        ];
    }
}
