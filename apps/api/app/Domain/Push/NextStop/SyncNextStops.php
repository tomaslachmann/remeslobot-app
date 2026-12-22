<?php

namespace App\Domain\Push\NextStop;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Push\Gateways\PushGateways;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Srovná telefony členů s jejich další zastávkou (#495); plánovač ho pouští každou minutu (`push:next-stop`). Nečeká
 * na události: konec termínu, přesun, zrušení, nový den i obnova živé aktivity vyjdou z porovnání toho, co je teď,
 * s tím, co zařízení dostalo naposledy. Co a kterým kanálem odejde, rozhoduje brána platformy. Selhání jednoho
 * člena nahlásí a pokračuje dalším; neodeslané se zkusí za minutu znovu.
 */
final readonly class SyncNextStops
{
    public function __construct(private PushGateways $gateways, private Actions $actions) {}

    public function run(): void
    {
        /** @var list<object{company_id: string, user_id: string}> $members */
        $members = DB::select('select company_id, user_id from next_stop_members()');
        $companies = [];
        foreach ($members as $member) {
            $companies[$member->user_id][] = $member->company_id;
        }
        foreach ($companies as $userId => $companyIds) {
            try {
                $this->sync((string) $userId, $companyIds);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** @param list<string> $companyIds firmy člena: telefon má jednu zastávku, tu nejbližší ze všech */
    private function sync(string $userId, array $companyIds): void
    {
        $now = CarbonImmutable::now();
        $stops = [];
        foreach ($companyIds as $companyId) {
            $stops[] = CompanyContext::run($companyId, fn () => NextStop::of($userId, Company::query()->findOrFail($companyId), $now));
        }
        $stops = array_values(array_filter($stops));
        usort($stops, fn (NextStop $a, NextStop $b) => CarbonImmutable::parse($a->startsAt) <=> CarbonImmutable::parse($b->startsAt));
        $devices = UserContext::run($userId, fn () => DB::table('devices')->where('user_id', $userId)->orderBy('id')
            ->get(['id', 'platform', 'push_token', 'live_activity_token', 'live_activity_start_token', 'live_activity_started_at', 'next_stop_sent'])->all());

        foreach ($devices as $row) {
            /** @var object{id: string, platform: string, push_token: string|null, live_activity_token: string|null, live_activity_start_token: string|null, live_activity_started_at: string|null, next_stop_sent: string|null} $row */
            $device = [
                'push_token' => $row->push_token,
                'live_activity_token' => $row->live_activity_token,
                'live_activity_start_token' => $row->live_activity_start_token,
                'live_activity_started_at' => $row->live_activity_started_at,
                'next_stop_sent' => $row->next_stop_sent,
            ];
            $changes = $this->gateways->get($row->platform)->nextStop($device, $stops[0] ?? null);
            if ($changes !== null) {
                $this->actions->run(Actor::user($userId), new RecordNextStop($row->id, $changes, $device));
            }
        }
    }
}
