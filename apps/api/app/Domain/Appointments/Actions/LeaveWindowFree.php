<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Appointments\Calendar\Detail\WindowDetail;
use App\Domain\Calendar\Actions\RecordBusyTime;
use App\Support\Database\TransactionLock;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * „Nech mi volno“ v detailu volného okna (#610): zapíše okno jako obsazený čas člena ({@see RecordBusyTime}), jen když
 * je pořád celé volné podle téže definice, jakou ukazuje detail ({@see WindowDetail::available()}). Detail na telefonu
 * mohl zestárnout: mezitím v okně vznikl termín, nebo už ho řemeslník obsadil. Obsadit čas přes termíny jde dál větou
 * Báře, ta je řemeslníkovi vypíše.
 *
 * Kontrola je uvnitř akce, aby opakování se stejným klíčem vrátilo původní výsledek, a pod zámkem pracovníka, který
 * bere i hlídač částí termínu (`appointment_days_guard`): souběžný termín ani druhé ťuknutí tak neproklouznou.
 */
final readonly class LeaveWindowFree implements Action, CustomerNever, FreeForUser
{
    public function __construct(public string $workerUserId, public TimeRange $window) {}

    /** @throws Rejection `window_not_free`, `window_unknown` a odmítnutí {@see RecordBusyTime} (skončené okno je `busy_time_in_past`) */
    public function handle(ActionContext $context): array
    {
        TransactionLock::acquire('appointment_days', strtolower("{$context->companyId()}:{$this->workerUserId}"));
        if ($this->window->end > CarbonImmutable::now()) {
            $this->assertFree();
        }

        return (new RecordBusyTime($this->workerUserId, $this->window))->handle($context);
    }

    /** @throws Rejection */
    private function assertFree(): void
    {
        $available = app(WindowDetail::class)->available($this->workerUserId, $this->window);
        if ($available === null) {
            throw new Rejection('window_unknown', 'Teď nejde ověřit, jestli je tenhle čas volný. Nic se nezapsalo.');
        }
        if (! $available) {
            throw new Rejection('window_not_free', 'Tenhle čas už není celý volný. Nic se nezapsalo.');
        }
    }
}
