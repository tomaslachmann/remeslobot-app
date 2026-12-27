<?php

namespace App\Domain\Push;

use App\Domain\Company\Membership;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\Proposals;
use App\Domain\Push\Consumers\NotifyTradesman;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Odeslání oznámení po konci okna ({@see NotifyTradesman}): každému aktivnímu členu firmy jedno oznámení
 * ({@see PushDigest}) na všechna jeho zařízení, když má v téhle firmě oznámení povolená ({@see PushDevices}). Opakování po pádu pošle totéž oznámení znovu a telefon ho
 * díky stejnému `collapseKey` sloučí. Eval sada job zahodí (prázdná fronta), push z evalu neodejde.
 */
final class SendPush implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $companyId, public string $since) {}

    public function handle(Proposals $proposals, PushDigest $digest, PushDevices $devices): void
    {
        // Oznámení na zamčené obrazovce zůstává: `Listing::Everything` bere i oznámení, která jen informují (#1822).
        // Okno se zavírá hned: návrh, který vznikne teď, otevře další a nepřijde nazmar. Začátek okna mohl
        // posunout návrh se starším vznikem, zpracovaný později.
        $opened = NotifyTradesman::opened($this->companyId)[1] ?? null;
        Cache::forget(NotifyTradesman::windowKey($this->companyId));
        $since = CarbonImmutable::parse($opened !== null && $opened < $this->since ? $opened : $this->since);

        foreach (CompanyContext::run($this->companyId, fn () => Membership::activeUserIds()) as $userId) {
            // Chyba u jednoho člena nezastaví ostatní a opakování jobu nepošle znovu těm, kterým už odešlo.
            try {
                $message = CompanyContext::run($this->companyId, fn () => UserContext::run($userId, fn () => $digest->build($proposals->waiting(listing: Listing::Everything), $since, $this->companyId)));
                if ($message !== null) {
                    $devices->send($this->companyId, $userId, $message);
                }
            } catch (Throwable $e) {
                Log::warning('Oznámení členu se nepodařilo složit nebo odeslat.', ['company_id' => $this->companyId, 'user_id' => $userId, 'exception' => $e::class]);
            }
        }
    }
}
