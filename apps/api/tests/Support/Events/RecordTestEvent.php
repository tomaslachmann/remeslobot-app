<?php

namespace Tests\Support\Events;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use Closure;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Testovací akce: zapíše testovací událost s hodnotou, před tím pustí `$during` a případně selže.
 */
final class RecordTestEvent implements Action, Free
{
    /** Pustí se uvnitř transakce akce, před zápisem události. */
    public static ?Closure $during = null;

    public function __construct(
        public int $value,
        public bool $fail = false,
    ) {}

    public function handle(ActionContext $context): array
    {
        if (self::$during !== null) {
            (self::$during)();
        }

        $context->record(TestEvent::class, (string) Str::uuid7(), ['value' => $this->value]);

        if ($this->fail) {
            throw new RuntimeException('Akce selhala po zápisu události.');
        }

        return [];
    }
}
