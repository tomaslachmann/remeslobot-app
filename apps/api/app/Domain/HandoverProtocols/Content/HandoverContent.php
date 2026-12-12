<?php

namespace App\Domain\HandoverProtocols\Content;

use App\Domain\Actions\Rejection;
use App\Domain\Files\StoredFiles;
use App\Domain\HandoverProtocols\HandoverProtocol;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Obsah předávacího protokolu: popis předané práce, výhrady a fotky jako odkazy na soubory firmy (#279).
 * Jedna definice mezí pro založení i úpravu; stejné meze drží CHECK v `handover_protocols`.
 */
final readonly class HandoverContent
{
    public const int MAX_TEXT = 5000;

    public const int MAX_PHOTOS = 30;

    public const string PHOTO_OF_OTHER_JOB = 'handover_photo_of_other_job';

    /** @param  list<string>  $photoFileIds */
    public function __construct(
        public string $work,
        public ?string $reservations = null,
        public array $photoFileIds = [],
    ) {}

    /**
     * Ověřený obsah: oříznutý text, prázdné výhrady jako žádné, fotky bez opakování a jen soubory firmy. Protokol jde
     * zákazníkovi, takže fotka jiné zakázky se odmítne; soubor bez zakázky (firmy, z rozhovoru) projde.
     *
     * @throws Rejection
     */
    public function checked(string $jobId): self
    {
        $work = trim($this->work);
        if ($work === '' || mb_strlen($work) > self::MAX_TEXT) {
            throw new Rejection('invalid_work', 'Popis předané práce musí mít 1 až '.self::MAX_TEXT.' znaků.');
        }
        $reservations = $this->reservations === null ? null : trim($this->reservations);
        if ($reservations !== null && mb_strlen($reservations) > self::MAX_TEXT) {
            throw new Rejection('invalid_reservations', 'Výhrady můžou mít nejvýš '.self::MAX_TEXT.' znaků.');
        }
        $photos = array_values(array_unique(array_map(strtolower(...), $this->photoFileIds)));
        if (count($photos) > self::MAX_PHOTOS) {
            throw new Rejection('too_many_photos', 'Protokol může mít nejvýš '.self::MAX_PHOTOS.' fotek.');
        }
        $missing = array_values(array_filter($photos, fn (string $id): bool => ! StoredFiles::exists($id)));
        if ($missing !== []) {
            throw new Rejection('photo_not_found', 'Některé fotky nejsou mezi soubory firmy.', ['photo_file_ids' => $missing]);
        }
        $foreign = array_values(array_filter($photos, fn (string $id): bool => ! in_array(StoredFiles::jobOf($id), [null, $jobId], true)));
        if ($foreign !== []) {
            throw new Rejection(self::PHOTO_OF_OTHER_JOB, 'Některé fotky patří k jiné zakázce.', ['photo_file_ids' => $foreign]);
        }

        return new self($work, $reservations === '' ? null : $reservations, $photos);
    }

    /** Zapíše fotky protokolu v tomto pořadí místo dosavadních. */
    public function writePhotos(HandoverProtocol $protocol): void
    {
        DB::table('handover_protocol_photos')->where('protocol_id', $protocol->id)->delete();
        DB::table('handover_protocol_photos')->insert(array_map(fn (string $file, int $index): array => [
            'id' => (string) Str::uuid7(),
            'company_id' => $protocol->company_id,
            'protocol_id' => $protocol->id,
            'file_id' => $file,
            'position' => $index + 1,
        ], $this->photoFileIds, array_keys($this->photoFileIds)));
    }
}
