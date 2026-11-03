<?php

namespace App\Domain\Files;

use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Dotazy na soubory firmy z aktivního kontextu pro ostatní moduly (subjekt návrhu, #160). */
final class StoredFiles
{
    public static function exists(string $fileId): bool
    {
        CompanyContext::active();

        return Str::isUuid($fileId) && DB::table('files')->where('id', $fileId)->exists();
    }
}
