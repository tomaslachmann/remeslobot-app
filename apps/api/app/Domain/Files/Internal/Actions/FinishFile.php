<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class FinishFile implements Action
{
    public function __construct(public string $objectId) {}

    public function handle(ActionContext $context): array
    {
        $updated = DB::table('file_objects')->where('id', $this->objectId)->whereIn('status', ['pending', 'ready'])
            ->update(['status' => 'ready', 'updated_at' => now()]);
        if ($updated !== 1) {
            throw new RuntimeException('Rozpracovaný soubor nelze dokončit.');
        }

        return [];
    }
}
