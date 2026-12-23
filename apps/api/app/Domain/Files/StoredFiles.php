<?php

namespace App\Domain\Files;

use App\Domain\Files\Conversion\ImageConverter;
use App\Domain\Files\Subjects\FileSubject;
use App\Domain\Files\Subjects\FileSubjectTypes;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Dotazy na soubory firmy z aktivního kontextu pro ostatní moduly (subjekt návrhu, #160; čekání na kontrolu, #504; převod, #1961). */
final class StoredFiles
{
    /** Jak dlouho od čisté kontroly virů čeká volající na převod obrázku, než ho použije bez něj (#1961). */
    public const int CONVERSION_WAIT_MINUTES = 15;

    /**
     * Kolik čistých obrázků má zakázka (#605, počet fotek v detailu návštěvy): soubory všech subjektů, které jí patří
     * ({@see FileSubject::idsOfJob()}: zakázka sama, zprávy její kapitoly, doklady), jen nahrané, oznámené a hotové.
     * Systémový soubor (dočasný JPEG převodu) se nepočítá, převedený obrázek je pořád jeden soubor. Jedním dotazem.
     */
    public static function jobImageCount(string $jobId): int
    {
        CompanyContext::active();
        $subjects = array_filter(array_map(fn (FileSubject $type) => [$type->name(), $type->idsOfJob($jobId)], app(FileSubjectTypes::class)->all()), fn (array $subject) => $subject[1] !== null);
        if ($subjects === []) {
            return 0;
        }

        return DB::table('files')->join('file_objects', function (JoinClause $join) {
            $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
        })->where(function (Builder $owned) use ($subjects) {
            foreach ($subjects as [$type, $ids]) {
                $owned->orWhere(fn (Builder $subject) => $subject->where('files.subject_type', $type)->whereIn('files.subject_id', $ids));
            }
        })->where('files.origin', Origin::Incoming->value)->where('files.announced', true)
            ->where('file_objects.status', FileObjectStatus::Ready->value)->where('file_objects.scan_status', ScanStatus::Clean->value)
            ->where('file_objects.mime', 'like', 'image/%')->count();
    }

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

    /**
     * Soubory přiložené ke zprávám `$messageIds`, v pořadí přiložení a jedním dotazem; zpráva bez příloh chybí. Říká
     * jen, že příloha je, ne že jde číst (kontrola virů).
     *
     * @param  list<string>  $messageIds
     * @return array<string, list<string>> ID souborů podle ID zprávy
     */
    public static function attachedTo(array $messageIds): array
    {
        CompanyContext::active();
        $attached = [];
        foreach (DB::table('attachments')->whereIn('message_id', $messageIds)->orderBy('created_at')->orderBy('id')->get(['message_id', 'file_id']) as $row) {
            if (is_string($row->message_id) && is_string($row->file_id)) {
                $attached[$row->message_id][] = $row->file_id;
            }
        }

        return $attached;
    }

    /**
     * Soubory, které přišly ve zprávách místnosti člověka `$personId` (#2284), od nejnovějšího, i ty, které zatím nebo
     * vůbec číst nejdou: o tom mluví `state` ({@see ScanStatus}). Jméno souboru od odesílatele se neuchovává.
     *
     * @return list<array{file_id: string, type: string, received_at: string, state: string}>
     */
    public static function receivedFrom(string $personId, int $limit): array
    {
        CompanyContext::active();
        $rows = RoomMessage::query()->toBase()->join('rooms', 'rooms.id', '=', 'room_messages.room_id')
            ->join('attachments', 'attachments.message_id', '=', 'room_messages.id')
            ->join('files', 'files.id', '=', 'attachments.file_id')
            ->join('file_objects', 'file_objects.id', '=', 'files.object_id')
            ->where('rooms.person_id', $personId)->where('room_messages.direction', MessageDirection::Inbound->value)
            ->where('files.announced', true)
            ->orderByDesc('room_messages.created_at')->orderByDesc('files.id')->limit($limit)
            ->get(['files.id', 'file_objects.mime', 'room_messages.created_at', 'file_objects.scan_status']);
        $files = [];
        foreach ($rows as $row) {
            if (is_string($row->id) && is_string($row->mime) && is_string($row->created_at) && is_string($row->scan_status)) {
                $files[] = ['file_id' => $row->id, 'type' => $row->mime, 'received_at' => $row->created_at, 'state' => $row->scan_status];
            }
        }

        return $files;
    }

    /**
     * Stránka dokončených souborů, které do firmy nahrál člověk (fotky, účtenky, přílohy), od nejstaršího (#1622), i těch,
     * které číst nejdou: o tom mluví `state`. Soubory, které vytvořil systém (PDF dokladů a nabídek), tu nejsou.
     *
     * @param  string|null  $after  ID posledního souboru předchozí stránky
     * @return list<array{file_id: string, subject_type: string, subject_id: string, type: string, size: int, state: ScanStatus, created_at: CarbonImmutable}>
     */
    public static function uploaded(?string $after, int $limit): array
    {
        CompanyContext::active();
        $rows = DB::table('files')->join('file_objects', function (JoinClause $join) {
            $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
        })->where('files.origin', Origin::Incoming->value)->where('files.announced', true)
            ->when($after !== null, fn (Builder $query) => $query->where('files.id', '>', $after))
            ->orderBy('files.id')->limit($limit)
            ->get(['files.id', 'files.subject_type', 'files.subject_id', 'files.created_at', 'file_objects.mime', 'file_objects.size', 'file_objects.scan_status']);
        $files = [];
        foreach ($rows as $row) {
            if (! is_string($row->id) || ! is_string($row->subject_type) || ! is_string($row->subject_id) || ! is_string($row->created_at)
                || ! is_string($row->mime) || ! is_numeric($row->size) || ! is_string($row->scan_status)) {
                throw new LogicException('Soubor má v databázi nečekaný tvar.');
            }
            $files[] = [
                'file_id' => $row->id, 'subject_type' => $row->subject_type, 'subject_id' => $row->subject_id, 'type' => $row->mime,
                'size' => (int) $row->size, 'state' => ScanStatus::from($row->scan_status), 'created_at' => CarbonImmutable::parse($row->created_at),
            ];
        }

        return $files;
    }

    /** Jak dopadla kontrola virů souboru firmy; `null` = firma ho nemá (cizí soubor RLS nevidí). */
    public static function scanStatusOf(string $fileId): ?ScanStatus
    {
        CompanyContext::active();
        $status = Str::isUuid($fileId) ? DB::table('files')
            ->join('file_objects', fn (JoinClause $join) => $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id'))
            ->where('files.id', $fileId)->where('files.announced', true)->value('file_objects.scan_status') : null;

        return is_string($status) ? ScanStatus::tryFrom($status) : null;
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
     * Čeká čistý nahraný obrázek firmy na převod na JPEG ({@see ImageConverter})? Volající, který převedenou podobu
     * potřebuje (render PDF), to zkusí znovu; po selhání převodu nebo u souboru, který převést nejde, je odpověď `false`.
     * Čekání má strop {@see self::CONVERSION_WAIT_MINUTES} od čisté kontroly (nebo nahrání): převod, který se nikdy
     * nespustil (ztracený job), tak neblokuje volajícího navždy a ten soubor použije bez převodu.
     */
    public static function awaitsConversion(string $fileId): bool
    {
        return self::needsConversion($fileId, now()->subMinutes(self::CONVERSION_WAIT_MINUTES));
    }

    /**
     * Má se čistý nahraný obrázek firmy převést (převod ještě nedoběhl ani neselhal)? Pro job převodu bez stropu
     * čekání; `$changedAfter` omezí odpověď na soubor, jehož kontrola virů (nebo nahrání) doběhla po tomto čase.
     */
    public static function needsConversion(string $fileId, ?CarbonInterface $changedAfter = null): bool
    {
        CompanyContext::active();
        $mime = Str::isUuid($fileId) ? DB::table('files')
            ->join('file_objects', function (JoinClause $join) {
                $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
            })
            ->where('files.id', $fileId)->where('files.origin', Origin::Incoming->value)->where('files.announced', true)
            ->whereNull('files.converted_at')->whereNull('files.conversion_failed_at')
            ->where('file_objects.status', FileObjectStatus::Ready->value)->where('file_objects.scan_status', ScanStatus::Clean->value)
            // Výsledek kontroly zapíše čas do objektu, nahrání (i obsahu už zkontrolovaného dřív) do souboru.
            ->when($changedAfter, fn ($query) => $query->whereRaw('greatest(files.updated_at, file_objects.updated_at) > ?', [$changedAfter]))
            ->value('file_objects.mime') : null;

        return is_string($mime) && app(ImageConverter::class)->converts($mime);
    }
}
