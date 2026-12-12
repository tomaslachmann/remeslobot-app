<?php

namespace App\Domain\Files;

use App\Domain\Files\Conversion\ImageConverter;
use App\Domain\Files\Subjects\FileSubject;
use App\Domain\Files\Subjects\FileSubjectTypes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Dotazy na soubory firmy z aktivního kontextu pro ostatní moduly (subjekt návrhu, #160; čekání na kontrolu, #504; převod, #1961). */
final class StoredFiles
{
    public static function exists(string $fileId): bool
    {
        CompanyContext::active();

        return Str::isUuid($fileId) && DB::table('files')->where('id', $fileId)->exists();
    }

    /**
     * Zakázka, ke které soubor patří přes svůj subjekt ({@see FileSubject::jobId()}); `null` = soubor zakázku nemá
     * (soubor firmy, člověka, zprávy mimo zakázku) nebo ho firma nemá.
     */
    public static function jobOf(string $fileId): ?string
    {
        CompanyContext::active();
        $file = Str::isUuid($fileId) ? DB::table('files')->where('id', $fileId)->first(['subject_type', 'subject_id']) : null;
        if ($file === null || ! is_string($file->subject_type) || ! is_string($file->subject_id)) {
            return null;
        }

        return app(FileSubjectTypes::class)->find($file->subject_type)?->jobId($file->subject_id);
    }

    /** Třída uchování souboru firmy (kdo za soubor odpovídá, {@see Retention\RetentionClass}); `null` = firma ho nemá. */
    public static function retentionClassOf(string $fileId): ?string
    {
        CompanyContext::active();
        $class = Str::isUuid($fileId) ? DB::table('files')->where('id', $fileId)->value('retention_class') : null;

        return is_string($class) ? $class : null;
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

    /**
     * Převedená podoba obrázku (JPEG pro PDF, #1961): ID systémového souboru téhož předmětu, nebo `null`, když
     * převod není hotový, selhal nebo se souboru netýká.
     */
    public static function convertedOf(string $fileId): ?string
    {
        CompanyContext::active();
        $converted = Str::isUuid($fileId) ? DB::table('files')->where('id', $fileId)->value('converted_file_id') : null;

        return is_string($converted) ? $converted : null;
    }

    /**
     * Čeká čistý nahraný obrázek firmy na převod na JPEG ({@see ImageConverter})? Volající, který převedenou podobu
     * potřebuje (render PDF), to zkusí znovu; po selhání převodu nebo u souboru, který převést nejde, je odpověď `false`.
     */
    public static function awaitsConversion(string $fileId): bool
    {
        CompanyContext::active();
        $mime = Str::isUuid($fileId) ? DB::table('files')
            ->join('file_objects', function (JoinClause $join) {
                $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
            })
            ->where('files.id', $fileId)->where('files.origin', Origin::Incoming->value)->where('files.announced', true)
            ->whereNull('files.converted_file_id')->whereNull('files.conversion_failed_at')
            ->where('file_objects.status', FileObjectStatus::Ready->value)->where('file_objects.scan_status', ScanStatus::Clean->value)
            ->value('file_objects.mime') : null;

        return is_string($mime) && app(ImageConverter::class)->converts($mime);
    }
}
