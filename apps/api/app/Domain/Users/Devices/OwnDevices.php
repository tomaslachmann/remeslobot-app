<?php

namespace App\Domain\Users\Devices;

use App\Support\Database\TransactionLock;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/**
 * Zařízení přihlášeného uživatele pro obrazovku Účet (#515); čte se v jeho `UserContext::run` pod RLS
 * uživatele, cizí zařízení tu nikdy nejsou. Na zařízení platí jen poslední přihlášení (jeden token), takže
 * `signed_in_at` je vznik jeho tokenu, tedy poslední přihlášení na zařízení, a `last_used_at` poslední použití
 * tokenu. Zařízení bez tokenu (jen zaregistrované) má `signed_in_at` vznik zařízení a `last_used_at` `null`.
 * Čas je na sekundy, jak ho drží databáze. Podpis odhlášení `signed_in_at` váže, takže po novém přihlášení
 * na zařízení starý podpis neplatí.
 */
final class OwnDevices
{
    /** Rozsah zámku {@see self::lock()}. */
    public const string LOCK = 'user_devices';

    /**
     * Do konce transakce drží přihlášení uživatele: nové přihlášení (`IssueAccessToken`) a odhlášení všech zařízení při
     * žádosti o smazání účtu (`RequestAccountDeletion`, #323) jdou za sebou, takže žádné přihlášení odhlášení nemine.
     */
    public static function lock(string $userId): void
    {
        TransactionLock::acquire(self::LOCK, strtolower($userId));
    }

    /**
     * @return list<array{id: string, platform: string, signed_in_at: string, last_used_at: string|null, current: bool}>
     */
    public static function all(?string $currentDeviceId): array
    {
        $devices = [];
        foreach (self::query()->orderByDesc('signed_in_at')->orderBy('devices.id')->get() as $row) {
            /** @var object{id: string, platform: string, signed_in_at: string, last_used_at: string|null} $row */
            $devices[] = [
                'id' => (string) $row->id,
                'platform' => (string) $row->platform,
                'signed_in_at' => self::stamp($row->signed_in_at),
                'last_used_at' => $row->last_used_at === null ? null : self::stamp($row->last_used_at),
                'current' => $row->id === $currentDeviceId,
            ];
        }

        return $devices;
    }

    /** Poslední přihlášení na zařízení `$deviceId` uživatele ve tvaru `signed_in_at`, nebo `null`, když zařízení není. */
    public static function signedInAt(string $deviceId): ?string
    {
        $signedInAt = self::query()->where('devices.id', $deviceId)->first()?->signed_in_at;

        return is_string($signedInAt) ? self::stamp($signedInAt) : null;
    }

    /** Název platformy pro text člověku z `lang/cs/devices.php` („iPhone“), nebo `null`, když ho platforma nemá. */
    public static function platformName(string $platform): ?string
    {
        $key = 'devices.platforms.'.$platform;

        return $platform !== '' && Lang::has($key) ? (string) __($key) : null;
    }

    private static function query(): Builder
    {
        return DB::table('devices')
            ->leftJoin('access_tokens', 'access_tokens.device_id', '=', 'devices.id')
            ->where('devices.user_id', UserContext::active())
            ->groupBy('devices.id', 'devices.platform', 'devices.created_at')
            ->select(['devices.id', 'devices.platform'])
            ->selectRaw('coalesce(max(access_tokens.created_at), devices.created_at) as signed_in_at')
            ->selectRaw('max(access_tokens.last_used_at) as last_used_at');
    }

    private static function stamp(string $value): string
    {
        return Carbon::parse($value)->toIso8601ZuluString();
    }
}
