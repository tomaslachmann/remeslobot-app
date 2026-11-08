<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Company\Company;
use App\Domain\Jobs\JobCustomer;
use App\Support\Time\SpokenTime;
use Illuminate\Support\Str;

/**
 * Tvrzení `appointment` (návrh §2.2, #628): Bára zákazníkovi řekne čas jeho termínu. Termín ve
 * scénáři není, oporu dá jen termín zákazníka místnosti ({@see ScriptContent::$personId}), firma je
 * vždy z tahu. Termín, který skončil (uvolněný, zrušený), oporu nedá: zákazníkovi by se řekl čas,
 * který už neplatí (moje volba k #628). Kontrola dostane i stav termínu.
 *
 * Do věty kód doplní začátek termínu tak, jak by ho řekl člověk, u práce o víc dnech začátek první
 * části (moje volba k #628). Třída rizika a konec tahu bez opory jako u volného času
 * * (`slot`): zakladatel 7. 11. 2026: „Bez ceny a termínu sama (Recommended)“.
 */
final readonly class AppointmentClaim implements ClaimKind, ConfirmUntilGranted
{
    public const string NAME = 'appointment';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            'appointment_id' => ['type' => 'string', 'description' => 'id termínu tohoto zákazníka (z výsledku hold_appointment nebo job_status). Místo dne a hodiny dej do textu {claim:n}: doplní se samy i s předložkou, třeba „ve středu 11. 11. v 9:00“.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        return $this->appointment($claim, $script)?->facts(Company::current()->timezone);
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $appointment = $this->appointment($claim, $script);

        return $appointment === null ? null : SpokenTime::on($appointment->startsAt(), Company::current()->timezone);
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function endsTurnWithoutSupport(): bool
    {
        return true;
    }

    /** @param  array<string, mixed>  $claim */
    private function appointment(array $claim, ScriptContent $script): ?Appointment
    {
        $id = $claim['appointment_id'] ?? null;
        $appointment = is_string($id) && Str::isUuid($id) ? Appointment::query()->whereKey($id)->first() : null;

        return $appointment !== null && $appointment->state->occupiesTime() && JobCustomer::of($appointment->job_id) === $script->personId ? $appointment : null;
    }
}
