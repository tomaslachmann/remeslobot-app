<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Slot;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Script\ScriptSlot;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\OwnAppointmentAdvice;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\OffersTimes;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\SingleIdClaim;
use App\Domain\Assistant\Worker\TurnWorker;
use App\Domain\Company\Company;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * Tvrzení `slot` (návrh §2.2, #628): Bára zákazníkovi nabídne volný čas na zaměření ze scénáře.
 * Den a hodinu do věty doplní kód tak, jak by je řekl člověk („ve středu 11. listopadu v 9:00“), v pásmu
 * firmy; Bára je sama nepíše.
 *
 * Třída rizika volná (#1789): odpověď, která tvrdí jen volné časy z kalendáře, odejde hned, bez karty
 * a bez oznámení řemeslníkovi. Rozhodnutí zakladatele 5. 12. 2026 (výběrem, doslova): „Rovnou, bez karty
 * (Doporučeno)“, s popisem „odpovědi s volnými časy z kalendáře odejdou hned. Cena, sleva a sliby mimo
 * kalendář jdou dál na kartu.“ Čas, který ve scénáři není (mezitím obsazený, vymyšlený), oporu nedá:
 * tah skončí předáním hned, stejně jako u ceny mimo scénář (moje volba k #628). Výjimkou je čas, který
 * zabral termín téhož zákazníka: Bára dostane další pokus s radou z tvrzení `appointment` (#812). Druhou výjimkou je
 * čas, který je dál volný, jen se počítal s jinou cestou řemeslníka, než známe teď (#143): typicky zákazník řekl adresu až
 * v tomhle tahu. Bára dostane radu podívat se na volná okna znovu, stejně jako u `free_window`.
 */
final readonly class SlotClaim implements Free, GuidesRetry, OffersTimes, SingleIdClaim
{
    public const string NAME = 'slot';

    /** Čas je v kalendáři volný, ale vznikl s jinou cestou, než jakou řemeslník pojede, nebo bez ní. */
    public const string TRAVEL_CHANGED = 'Tenhle čas ze scénáře už neplatí, protože cesta řemeslníka k zákazníkovi teď vychází jinak, než když čas vznikl. Nic neodešlo a zákazníkovi o cestě neříkej. Aktuální volná okna zjisti přes list_free_slots a řekni čas z nich.';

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

    public function retryAdvice(array $claim, ScriptContent $script): ?string
    {
        $id = $claim['slot_id'] ?? null;
        $worker = TurnWorker::userId();
        $company = Company::current();
        $slot = is_string($id) && $worker !== null ? ScriptSlot::fromId($id, $company->id, $worker, $company->timezone) : null;
        if ($slot === null) {
            return null;
        }

        // Kalendář se bere z kontejneru až tady: modul žije celý běh workeru a svátky jsou scoped (jako u `free_window`).
        return app(OwnAppointmentAdvice::class)->of($worker, $slot->during, $script)
            ?? (app(AlternativeSlots::class)->stillFree($worker, $slot->during, CarbonImmutable::now()) ? self::TRAVEL_CHANGED : null);
    }

    /** Začátek nabízeného času ze `slot_id` téže firmy a řemeslníka tahu; cizí nebo neznámé id nic nenabízí (#1815). */
    public function offeredStarts(array $claim): array
    {
        $id = $claim['slot_id'] ?? null;
        $worker = TurnWorker::userId();
        $company = Company::current();
        $slot = is_string($id) && $worker !== null ? ScriptSlot::fromId($id, $company->id, $worker, $company->timezone) : null;

        return $slot === null ? [] : [$slot->during->start];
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
