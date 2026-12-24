<?php

namespace App\Domain\Files\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Internal\Actions\DeleteFile;
use App\Domain\Files\Internal\Jobs\DeleteErasedContent;
use App\Domain\Files\Retention\RetentionClasses;
use App\Domain\Files\Subjects\ErasedWithPerson;
use App\Domain\Files\Subjects\FileSubjectTypes;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use App\Support\Database\Transaction;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Krok výmazu člověka pro soubory v úložišti (#1569, ADR 0040: „fotky mimo doklady“). Které soubory to jsou, říká modul
 * subjektu ({@see ErasedWithPerson}): soubory o člověku a sloučených, soubory jeho zpráv a soubory jeho zakázek, které
 * dovolí smazat jejich retenční třída.
 *
 * Soubor, na který ukazuje jiný záznam (podepsaný protokol, náklad s účtenkou, přečtená fotka ceníku), zůstane: drží
 * ho cizí klíč databáze, takže výjimku nejde zapomenout u žádného dalšího záznamu. Přiložený soubor naopak výmaz
 * odmítne celý ({@see DeleteFile}): přílohy odebírá krok místností a zapomenutá by jinak zůstala potichu.
 *
 * V transakci zmizí vazba a obsah přejde do výmazu. Z úložiště ho smaže až po potvrzení {@see DeleteErasedContent};
 * vrácený výmaz se tak obsahu nedotkne a co job nestihne, dokončí obnova (`files:recover`).
 *
 * Běží po krocích místností, protokolů, dokumentů a nákladů ({@see FilesErasureServiceProvider}). Obsahy zamyká v pořadí podle ID.
 */
final readonly class FilesErasureStep implements ErasureStep
{
    /** Odmítnutí cizím klíčem: `foreign_key_violation`, od PostgreSQL 18 u RESTRICT `restrict_violation`. */
    private const array REFERENCED = ['23503', '23001'];

    public function __construct(private FileSubjectTypes $subjects, private RetentionClasses $classes) {}

    public function name(): string
    {
        return 'files';
    }

    /** @throws FileRejected soubor přiložený ke zprávě, kterou výmaz nechává */
    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $files = [];
        foreach ($this->subjects->all() as $subject) {
            if ($subject instanceof ErasedWithPerson) {
                $files += $this->filesOf($subject, $personIds);
            }
        }
        self::removeAll($context, $files);
    }

    /**
     * Smaže soubory `$files` stejnou cestou jako krok: soubor, který drží jiný záznam, zůstane, obsah po poslední vazbě
     * jde z úložiště až po potvrzení výmazu. Volá ho i krok výmazu, který své soubory nenajde podle subjektu (soubory
     * z rozhovoru řemeslníka, které patří firmě). Obsahy zamyká v pořadí podle ID.
     *
     * @param  array<string, string>  $files  ID obsahu podle ID souboru
     *
     * @throws FileRejected soubor přiložený ke zprávě, kterou výmaz nechává
     */
    public static function removeAll(ActionContext $context, array $files): void
    {
        asort($files);
        $contents = [];
        foreach (array_keys($files) as $fileId) {
            $contents[] = self::remove($context, $fileId);
        }
        foreach (array_filter($contents) as $objectId) {
            dispatch(new DeleteErasedContent($context->companyId(), $objectId))->afterCommit();
        }
    }

    /**
     * @param  non-empty-list<string>  $personIds
     * @return array<string, string> ID obsahu podle ID souboru
     */
    private function filesOf(ErasedWithPerson $subject, array $personIds): array
    {
        $rows = DB::table('files')->where('subject_type', $subject->name())
            ->where(fn (Builder $files) => $subject->whereErased($files, $personIds))->get(['id', 'object_id', 'retention_class']);
        $files = [];
        foreach ($rows as $row) {
            if (is_string($row->id) && is_string($row->object_id) && is_string($row->retention_class)
                && (! $subject->keptByRetention() || $this->classes->find($row->retention_class)?->mayDelete($row->id) === true)) {
                $files[$row->id] = $row->object_id;
            }
        }

        return $files;
    }

    /**
     * @return string|null ID obsahu, který po souboru přešel do výmazu; `null`, když obsah nebo soubor zůstává
     *
     * @throws FileRejected
     */
    private static function remove(ActionContext $context, string $fileId): ?string
    {
        try {
            // Savepoint: soubor, který drží jiný záznam, nesmí shodit celý výmaz.
            $removed = Transaction::run(fn (): array => DeleteFile::remove($context, $fileId));
        } catch (QueryException $e) {
            if (! in_array($e->getCode(), self::REFERENCED, true)) {
                throw $e;
            }

            return null;
        }

        return $removed['object_id'] ?? null;
    }
}
