<?php

namespace App\Domain\Push\NextStop;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Push\PushDevices;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Srovná telefony členů s jejich další zastávkou (#495); plánovač ho pouští každou minutu (`push:next-stop`). Nečeká
 * na události: konec termínu, přesun, zrušení, nový den i obnova živé aktivity vyjdou z porovnání toho, co je teď,
 * s tím, co zařízení dostalo naposledy. Co a kterým kanálem odejde, rozhoduje brána platformy. Selhání jednoho
 * zařízení nebo člena nezastaví ostatní; neodeslané se zkusí za minutu znovu. Zařízení, kterému jde zastávka na token
 * oznámení, ji dostane jen z firem, kde má člen k oznámením přístup; po jeho odebrání se zruší.
 *
 * Posílá se po jednom, takže výpadek poskytovatele běh protáhne: po {@see self::MAX_MINUTES} skončí, ať nepřežije zámek
 * plánovače a druhý běh neposílá totéž. Pořadí členů je náhodné, aby při výpadku nečekali pokaždé titíž.
 *
 * @phpstan-import-type NextStopDevice from NextStop
 */
final readonly class SyncNextStops
{
    private const int MAX_MINUTES = 3;

    public function __construct(private PushGateways $gateways, private PushDevices $pushDevices, private Actions $actions) {}

    public function run(): void
    {
        /** @var list<object{company_id: string, user_id: string}> $members */
        $members = DB::select('select company_id, user_id from next_stop_members()');
        $companies = [];
        foreach ($members as $member) {
            $companies[$member->user_id][] = $member->company_id;
        }
        $deadline = CarbonImmutable::now()->addMinutes(self::MAX_MINUTES);
        $userIds = array_keys($companies);
        shuffle($userIds);
        foreach ($userIds as $userId) {
            if (CarbonImmutable::now() >= $deadline) {
                Log::warning('Rozesílání další zastávky nestihlo všechny členy, zbytek dostane další běh.');

                return;
            }
            try {
                $this->sync((string) $userId, $companies[$userId]);
            } catch (Throwable $e) {
                // Jen třída: zpráva výjimky z databáze nese hodnoty dotazu, tedy tokeny a osobní údaje.
                Log::warning('Další zastávku člena se nepodařilo spočítat.', ['user_id' => $userId, 'exception' => $e::class]);
            }
        }
    }

    /** @param list<string> $companyIds firmy člena: telefon má jednu zastávku, tu nejbližší ze všech */
    private function sync(string $userId, array $companyIds): void
    {
        $now = CarbonImmutable::now();
        $stops = [];
        foreach ($companyIds as $companyId) {
            $stops[$companyId] = CompanyContext::run($companyId, fn () => NextStop::of($userId, Company::query()->findOrFail($companyId), $now));
        }
        $stops = array_filter($stops);
        uasort($stops, fn (NextStop $a, NextStop $b) => CarbonImmutable::parse($a->startsAt) <=> CarbonImmutable::parse($b->startsAt));
        $notified = array_filter($stops, fn (string $companyId): bool => $this->pushDevices->allowed($companyId, $userId), ARRAY_FILTER_USE_KEY);
        /** @var list<\stdClass> $devices */
        $devices = UserContext::run($userId, fn () => DB::table('devices')->where('user_id', $userId)->orderBy('id')
            ->get(['id', 'platform', ...NextStop::DEVICE_COLUMNS])->all());

        foreach ($devices as $row) {
            /** @var \stdClass&object{id: string, platform: string} $row */
            try {
                $mine = $this->gateways->get($row->platform)->nextStopNeedsNotifications() ? $notified : $stops;
                $this->syncDevice($userId, $row->id, $row->platform, NextStop::device($row), array_first($mine));
            } catch (Throwable $e) {
                Log::warning('Další zastávku se na zařízení nepodařilo poslat.', ['device_id' => $row->id, 'exception' => $e::class]);
            }
        }
    }

    /** @param NextStopDevice $device */
    private function syncDevice(string $userId, string $id, string $platform, array $device, ?NextStop $stop): void
    {
        $changes = $this->gateways->get($platform)->nextStop($device, $stop?->waitsForMorning($device) === true ? null : $stop);
        if ($changes === null) {
            return;
        }
        if ($device['push_token'] !== null && array_key_exists('push_token', $changes)) {
            // Odmítnutý push token se maže jedinou cestou, stejně jako u oznámení.
            $this->pushDevices->forget($userId, $id, $platform, $device['push_token']);

            return;
        }
        $this->actions->run(Actor::user($userId), new RecordNextStop($id, $changes, $device));
    }
}
