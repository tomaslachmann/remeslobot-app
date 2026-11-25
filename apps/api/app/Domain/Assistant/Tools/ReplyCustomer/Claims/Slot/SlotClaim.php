<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Slot;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Script\ScriptSlot;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\OwnAppointmentAdvice;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\OffersTime;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\SingleIdClaim;
use App\Domain\Assistant\Worker\TurnWorker;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Support\Time\SpokenTime;

/**
 * Tvrzení `slot` (návrh §2.2, #628): Bára zákazníkovi nabídne volný čas na zaměření ze scénáře.
 * Den a hodinu do věty doplní kód tak, jak by je řekl člověk („ve středu 11. listopadu v 9:00“), v pásmu
 * firmy; Bára je sama nepíše.
 *
 * Třída rizika „na potvrzení, dokud řemeslník oblast nepovolí“ (zakladatel 7. 11. 2026: „Bez ceny
 * a termínu sama (Recommended)“): bez povolení jde odpověď na kartu, s povolením odejde sama
 * a řemeslník dostane zprávu. Čas, který ve scénáři není (mezitím obsazený, vymyšlený), oporu nedá:
 * tah skončí předáním hned, stejně jako u ceny mimo scénář (moje volba k #628). Výjimkou je čas, který
 * zabral termín téhož zákazníka: Bára dostane další pokus s radou z tvrzení `appointment` (#812).
 */
final readonly class SlotClaim implements ConfirmUntilGranted, GuidesRetry, OffersTime, SingleIdClaim
{
    public const string NAME = 'slot';

    public function name(): string
    {
        return self::NAME;
    }

    public function idKey(): string
    {
        return 'slot_id';
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            $this->idKey() => ['type' => 'string', 'description' => 'id volného času na zaměření ze scénáře (survey_slots), který zákazníkovi nabízíš. Místo dne a hodiny dej do textu {claim:n}: doplní se samy i s předložkou, třeba „ve středu 11. listopadu v 9:00“.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        return $this->slot($claim, $script)?->data();
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $slot = $this->slot($claim, $script);

        return $slot === null ? null : SpokenTime::on($slot->during->start, Company::current()->timezone);
    }

    public function offeredTimes(array $claim, ScriptContent $script): array
    {
        $slot = $this->slot($claim, $script);
        $worker = TurnWorker::userId();

        return $slot === null || $worker === null ? [] : [['worker_user_id' => $worker, 'kind' => AppointmentKind::Survey, 'during' => $slot->during]];
    }

    public function retryAdvice(array $claim, ScriptContent $script): ?string
    {
        $id = $claim['slot_id'] ?? null;
        $worker = TurnWorker::userId();
        $company = Company::current();
        $slot = is_string($id) && $worker !== null ? ScriptSlot::fromId($id, $company->id, $worker, $company->timezone) : null;

        return $slot === null ? null : app(OwnAppointmentAdvice::class)->of($worker, $slot->during, $script);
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
    private function slot(array $claim, ScriptContent $script): ?ScriptSlot
    {
        $id = $claim['slot_id'] ?? null;

        return is_string($id) ? $script->slot($id) : null;
    }
}
