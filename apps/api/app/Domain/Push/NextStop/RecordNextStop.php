<?php

namespace App\Domain\Push\NextStop;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use Illuminate\Support\Facades\DB;

/**
 * Zapíše, co zařízení s další zastávkou dostalo (nebo že poskytovatel token odmítl). Jen když zařízení má pořád
 * tytéž tokeny, se kterými se posílalo: token zaregistrovaný mezitím se nepřepíše a za minutu se srovná znovu.
 */
final readonly class RecordNextStop implements UserAction
{
    private const array TOKENS = ['push_token', 'live_activity_token', 'live_activity_start_token'];

    /**
     * @param  array<string, string|null>  $changes
     * @param  array<string, string|null>  $seen  zařízení, jak se přečetlo před odesláním
     */
    public function __construct(public string $deviceId, public array $changes, public array $seen) {}

    public function handle(ActionContext $context): array
    {
        $device = DB::table('devices')->where('id', $this->deviceId);
        foreach (self::TOKENS as $column) {
            $device->whereRaw("{$column} is not distinct from ?", [$this->seen[$column]]);
        }
        $device->update([...$this->changes, 'updated_at' => now()]);

        return ['device_id' => $this->deviceId];
    }
}
