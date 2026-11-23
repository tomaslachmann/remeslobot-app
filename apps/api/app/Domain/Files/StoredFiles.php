<?php

namespace App\Domain\Files;

use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Dotazy na soubory firmy z aktivního kontextu pro ostatní moduly (subjekt návrhu, #160; čekání na kontrolu, #504). */
final class StoredFiles
{
    public static function exists(string $fileId): bool
    {
        CompanyContext::active();

        return Str::isUuid($fileId) && DB::table('files')->where('id', $fileId)->exists();
    }

    /**
     * Čeká soubor firmy na kontrolu virů? Čtení ho do té doby nevydá (404 jako cizí soubor,
     * {@see Files::read()}); volající tak pozná, že má říct „ještě se kontroluje“, ne „nenašla jsem“.
     * Cizí soubor RLS nevidí, takže odpověď je `false` a nic neprozradí.
     */
    public static function awaitsScan(string $fileId): bool
    {
        CompanyContext::active();

        return Str::isUuid($fileId) && DB::table('files')
            ->join('file_objects', function (JoinClause $join) {
                $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
            })
            ->where('files.id', $fileId)->where('files.announced', true)
            ->where('file_objects.status', FileObjectStatus::Ready->value)->where('file_objects.scan_status', ScanStatus::Pending->value)
            ->exists();
    }
}
