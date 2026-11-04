<?php

namespace App\Domain\Files;

use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Files\Subjects\FileSubjectTypes;
use App\Domain\Rooms\RoomCustomer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Zákazník souboru pro akci, která ho deklaruje ({@see ConcernsCustomer}): zákazník subjektu
 * souboru (zakázka, zpráva, člověk; modul subjektu), u přílohy zákazník místnosti zprávy. Čte ve
 * firmě z `CompanyContext::run()` volajícího; soubor, přílohu ani subjekt jiné firmy nenajde (404).
 * `null` = soubor zákazníka nemá (soubor firmy).
 */
final class FileCustomer
{
    /** @throws ModelNotFoundException */
    public static function ofSubject(string $subjectType, string $subjectId): ?string
    {
        $subject = app(FileSubjectTypes::class)->find($subjectType) ?? throw self::notFound();

        return $subject->customerId($subjectId);
    }

    /** @throws ModelNotFoundException */
    public static function ofFile(string $fileId): ?string
    {
        $file = Str::isUuid($fileId) ? DB::table('files')->where('id', $fileId)->first() : null;
        if ($file === null || ! is_string($file->subject_type) || ! is_string($file->subject_id)) {
            throw self::notFound();
        }

        return self::ofSubject($file->subject_type, $file->subject_id);
    }

    /** @throws ModelNotFoundException */
    public static function ofAttachment(string $attachmentId): ?string
    {
        $messageId = Str::isUuid($attachmentId) ? DB::table('attachments')->where('id', $attachmentId)->value('message_id') : null;

        return is_string($messageId) ? RoomCustomer::ofMessage($messageId) : throw self::notFound();
    }

    /** @return ModelNotFoundException<Model> */
    private static function notFound(): ModelNotFoundException
    {
        return new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
    }
}
