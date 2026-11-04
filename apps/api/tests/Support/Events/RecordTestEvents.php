<?php

namespace Tests\Support\Events;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use Illuminate\Support\Str;

/**
 * Testovací akce: zapíše najednou `$count` testovacích událostí s hodnotami 1 … `$count`
 * (nahromaděný log bez tisíce akcí).
 */
final readonly class RecordTestEvents implements Action, Free
{
    public function __construct(public int $count) {}

    public function handle(ActionContext $context): array
    {
        for ($value = 1; $value <= $this->count; $value++) {
            $context->record(TestEvent::class, (string) Str::uuid7(), ['value' => $value]);
        }

        return [];
    }
}
