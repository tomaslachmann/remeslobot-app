<?php

namespace App\Domain\Push;

use App\Domain\Company\Membership;
use App\Domain\Proposals\Proposals;
use App\Domain\Push\Consumers\NotifyTradesman;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Odeslání oznámení po konci okna ({@see NotifyTradesman}): každému aktivnímu členu firmy jedno oznámení
 * ({@see PushDigest}) na všechna jeho zařízení. Opakování po pádu pošle totéž oznámení znovu a telefon ho
 * díky stejnému `collapseKey` sloučí. Eval sada job zahodí (prázdná fronta), push z evalu neodejde.
 */
final class SendPush implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $companyId, public string $since) {}

    public function handle(Proposals $proposals, PushDigest $digest, PushDevices $devices): void
    {
        // Okno se zavírá hned: návrh, který vznikne teď, otevře další a nepřijde nazmar.
        Cache::forget(NotifyTradesman::windowKey($this->companyId));
        $since = CarbonImmutable::parse($this->since);

        foreach (CompanyContext::run($this->companyId, fn () => Membership::activeUserIds()) as $userId) {
            $message = CompanyContext::run($this->companyId, fn () => UserContext::run($userId, fn () => $digest->build($proposals->waiting(), $since, $this->companyId)));
            if ($message !== null) {
                $devices->send($userId, $message);
            }
        }
    }
}
