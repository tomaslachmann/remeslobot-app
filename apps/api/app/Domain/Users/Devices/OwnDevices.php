<?php

namespace App\Domain\Users\Devices;

use App\Support\Tenancy\UserContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Zařízení přihlášeného uživatele pro obrazovku Účet (#515); čte se v jeho `UserContext::run` pod RLS
 * uživatele, cizí zařízení tu nikdy nejsou. Poslední použití je poslední použití tokenu zařízení
 * (na zařízení platí jen poslední přihlášení); zařízení bez tokenu ho nemá. `signed_in_at` je vznik
 * zařízení: podpis odhlášení ho váže, takže na znovu přihlášeném telefonu se stejným ID neplatí.
 */
final class OwnDevices
{
    /**
     * @return list<array{id: string, platform: string, signed_in_at: string, last_used_at: string|null, current: bool}>
     */
    public static function all(?string $currentDeviceId): array
    {
        $rows = DB::table('devices')
            ->leftJoin('access_tokens', 'access_tokens.device_id', '=', 'devices.id')
            ->where('devices.user_id', UserContext::active())
            ->groupBy('devices.id', 'devices.platform', 'devices.created_at')
            ->orderByDesc('devices.created_at')->orderBy('devices.id')
            ->get(['devices.id', 'devices.platform', 'devices.created_at', DB::raw('max(access_tokens.last_used_at) as last_used_at')]);
        $devices = [];
        foreach ($rows as $row) {
            /** @var object{id: string, platform: string, created_at: string, last_used_at: string|null} $row */
            $devices[] = [
                'id' => (string) $row->id,
                'platform' => (string) $row->platform,
                'signed_in_at' => self::stamp($row->created_at),
                'last_used_at' => $row->last_used_at === null ? null : self::stamp($row->last_used_at),
                'current' => $row->id === $currentDeviceId,
            ];
        }

        return $devices;
    }

    /** Vznik zařízení `$deviceId` uživatele ve tvaru `signed_in_at`, nebo `null`, když zařízení není. */
    public static function signedInAt(string $deviceId): ?string
    {
        $createdAt = DB::table('devices')->where('id', $deviceId)->where('user_id', UserContext::active())->value('created_at');

        return is_string($createdAt) ? self::stamp($createdAt) : null;
    }

    private static function stamp(string $value): string
    {
        return Carbon::parse($value)->toIso8601ZuluString('microsecond');
    }
}
