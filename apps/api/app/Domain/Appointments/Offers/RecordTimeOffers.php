<?php

namespace App\Domain\Appointments\Offers;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\People\Merge\UnmergedPerson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Zapíše časy, které Bára zákazníkovi nabídla ve zprávě `$messageId` (#714). Nic neslibuje ani
 * neposílá, jen si pamatuje, co už zákazníkovi řekla, proto volná třída rizika. Podržení záznam nečte,
 * lhůta je jedna pro každý čas ({@see HoldDeadline}); `hold_deadline` je běžná lhůta z chvíle nabídky.
 * Strana zákazníka ji provést nesmí (`customer_never`): záznam říká, co nabídla Bára, ne zákazník.
 * Zapisuje systém firmy po přijetí zprávy odchozími zprávami, v jedné transakci s nimi. Nabídka pro
 * sloučeného člověka se zapíše na výsledného ({@see UnmergedPerson::shareCurrent()}).
 */
final readonly class RecordTimeOffers implements Action, ConcernsCustomer, CustomerNever, Free
{
    /**
     * @param  string  $offeredAt  chvíle, kdy čas prošel lhůtou při sestavení nabídky (ISO 8601)
     * @param  list<array{worker_user_id: string, kind: string, starts_at: string, ends_at: string}>  $offers
     */
    public function __construct(
        public string $personId,
        public string $messageId,
        public string $offeredAt,
        public array $offers,
    ) {}

    public function customerId(): string
    {
        return $this->personId;
    }

    public function handle(ActionContext $context): array
    {
        // Zpráva už odešla, odmítnout nejde: sloučený zákazník se přesměruje na výsledného (#1113). První zámek
        // akce, takže nabídka souběžná se sloučením skončí na výsledném. Z odpovědi běží až po `QueueMessage`, který
        // člověka zamkl stejně už před místností.
        $person = UnmergedPerson::shareCurrent($this->personId);
        // Sloupec je povinný; nikdo ho teď nečte (lhůta podržení je jedna, `HoldDeadline`).
        $holdDeadline = app(HoldDeadline::class)->regular(CarbonImmutable::parse($this->offeredAt))->toIso8601String();

        foreach ($this->offers as $offer) {
            DB::table('time_offers')->insert([
                ...$offer,
                'id' => (string) Str::uuid7(),
                'company_id' => $context->companyId(),
                'person_id' => $person->id,
                'message_id' => $this->messageId,
                'offered_at' => $this->offeredAt,
                'hold_deadline' => $holdDeadline,
            ]);
        }

        return ['offers' => count($this->offers)];
    }
}
