<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use Illuminate\Support\Facades\DB;

/** Vloží testovací starou hodnotu pásma bez modelového castu. */
final readonly class SetRawTimezone implements Action, Free
{
    public function __construct(public string $timezone) {}

    public function handle(ActionContext $context): array
    {
        DB::table('companies')->where('id', $context->companyId())->update(['timezone' => $this->timezone]);

        return [];
    }
}
