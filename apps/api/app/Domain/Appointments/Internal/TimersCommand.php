<?php

namespace App\Domain\Appointments\Internal;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Appointments\Actions\RunAppointmentTimer;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Provede časovače termínů, na které přišla řada (lhůta, připomínka), napříč firmami; plánovač
 * ho pouští každou minutu. Místa najde úzká funkce `appointment_timers_due`, každý termín se mění
 * akcí své firmy pod RLS. Selhání jednoho termínu nahlásí a pokračuje dalším; časovač zůstane
 * naplánovaný, takže se zkusí znovu.
 */
final class TimersCommand extends Command
{
    protected $signature = 'appointments:timers {--limit=500 : Kolik termínů nejvýš zpracovat}';

    protected $description = 'Uvolní nepotvrzené termíny, připomene je zákazníkům a zeptá se řemeslníka';

    public function handle(Actions $actions): int
    {
        /** @var list<object{company_id: string, id: string, timer: string, timer_at: string}> $due */
        $due = DB::select('select company_id, id, timer, timer_at from appointment_timers_due(?, ?)', [now(), (int) $this->option('limit')]);
        $applied = 0;

        foreach ($due as $row) {
            [$companyId, $appointmentId, $timer] = [(string) $row->company_id, (string) $row->id, (string) $row->timer];
            // Klíč nese i čas časovače: týž časovač se po novém čase termínu naplánuje znovu.
            $key = "appointment:{$appointmentId}:timer:{$timer}:".Carbon::parse((string) $row->timer_at)->getTimestamp();

            try {
                $result = $actions->run(Actor::system($companyId), new RunAppointmentTimer($appointmentId, $timer), $key);
                $applied += $result->ok() && $result->data['applied'] !== null ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
            }
        }

        $this->info("Časovače termínů: {$applied} z ".count($due).'.');

        return self::SUCCESS;
    }
}
