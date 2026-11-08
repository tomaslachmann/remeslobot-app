<?php

namespace App\Domain\Appointments\Offers;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Zapíše časy, které Bára zákazníkovi nabídla ve zprávě `$messageId` (#714). Nic neslibuje ani
 * neposílá, jen si pamatuje, co už zákazníkovi řekla ({@see OfferedTimes}), proto volná třída rizika.
 * Strana zákazníka ji provést nesmí (`customer_never`): vlastní nabídkou by si zákazník posunul lhůtu.
 * Zapisuje systém firmy po přijetí zprávy odchozími zprávami, v jedné transakci s nimi.
 */
final readonly class RecordTimeOffers implements Action, ConcernsCustomer, CustomerNever, Free
{
    /**
     * @param  list<array{worker_user_id: string, kind: string, starts_at: string, ends_at: string}>  $offers
     */
    public function __construct(
        public string $personId,
        public string $messageId,
        public array $offers,
    ) {}

    public function customerId(): string
    {
        return $this->personId;
    }

    public function handle(ActionContext $context): array
    {
        $now = CarbonImmutable::now();

        foreach ($this->offers as $offer) {
            DB::table('time_offers')->insert([
                ...$offer,
                'id' => (string) Str::uuid7(),
                'company_id' => CompanyContext::current(),
                'person_id' => $this->personId,
                'message_id' => $this->messageId,
                'offered_at' => $now->toIso8601String(),
            ]);
        }

        return ['offers' => count($this->offers)];
    }
}
