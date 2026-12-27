<?php

namespace App\Domain\PhoneCalls;

use App\Domain\PhoneCalls\Actions\RecordPhoneCall;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use stdClass;

/**
 * Hovor (CONTEXT: Hovor, #255). Zapisuje ho jen {@see RecordPhoneCall}. Číslo volajícího nenese, je u člověka místnosti.
 *
 * @property string $id
 * @property string $company_id
 * @property string $call_id ID hovoru od služby voice
 * @property string|null $room_id místnost volajícího; `null` u skrytého, neplatného nebo vyřazeného čísla
 * @property CarbonImmutable $started_at
 * @property stdClass $answer odpověď na začátek hovoru podle kontraktu `phone/open-call.json`; objekt, ne pole, aby prázdné `{}` zůstalo `{}`
 */
final class PhoneCall extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'phone_calls';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'answer' => 'object'];
    }
}
