<?php

namespace App\Domain\Papers\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Files\Retention\PaperPdfRetention;
use App\Domain\Papers\Paper;
use App\Domain\Papers\PaperOwner;
use App\Domain\Papers\PaperVersion;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;

/**
 * Krok výmazu člověka pro dokumenty (#2297, ADR 0040). Dokument je volný text o zákazníkovi a každá verze nese snímek
 * jeho údajů, takže nezamčený dokument na člověka i u jeho zakázek se smaže celý se všemi verzemi, i zahozený. Zamčený
 * (už ho někdo podepsal) je doklad o dohodě a zůstane beze změny, jako podepsaný předávací protokol.
 *
 * Zakázka mohla mezitím přejít na jiného zákazníka (`ChangeJobCustomer`). Je-li poslední verze jejího nezamčeného
 * dokumentu psaná ještě pro vymazaného, smaže se dokument celý (zakladatel 23. 12. 2026: „Smazat celý dokument
 * (Doporučeno)“); upravený až po přesunu zůstane bez verzí se snímkem vymazaného.
 *
 * Název a bloky zmizí i ze vstupů příkazů jeho dokumentů, i zamčených a i odmítnutých pokusů (#1570). U dokumentu, který
 * zůstal zakázce jiného zákazníka, jen ze vstupů z doby, kdy zakázka byla vymazaného ({@see JobTenures}). Úpravu
 * už smazaného dokumentu uloží bez textu {@see InvocationInput::afterRefusal()}.
 *
 * Zámky: člověk → zakázka → dokument, stejně jako u zápisu ({@see PaperOwner}), takže souběžná úprava počká a odmítne se.
 *
 * Fotky v blocích jsou jen odkazy na soubory zakázky, zprávy nebo firmy. Řádky `paper_renders` zmizí s verzemi.
 * TODO(#1569): soubor PDF a jeho obsah v úložišti po nich musí smazat krok souborů ({@see PaperPdfRetention}).
 */
final readonly class PapersErasureStep implements ErasureStep
{
    public function __construct(private JobTenures $tenures) {}

    public function name(): string
    {
        return 'papers';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $jobIds = JobCustomer::lockJobsOf($personIds);
        $papers = Paper::query()
            ->where(fn (Builder $paper) => $paper->whereIn('person_id', $personIds)->orWhereIn('job_id', $jobIds)
                ->orWhereIn('id', self::snapshotsOf($personIds)->select('paper_id')))
            ->orderBy('id')->lockForUpdate()->get();
        // Dokumenty vymazaného a ty, které se s ním smažou: jejich vstupy se redigují bez ohledu na období.
        $theirs = [];
        foreach ($papers as $paper) {
            $own = in_array($paper->person_id, $personIds, true) || in_array($paper->job_id, $jobIds, true);
            $erased = $paper->locked_at === null && ($own || ! self::keepWithoutSnapshots($paper, $personIds));
            if ($erased) {
                PaperVersion::query()->where('paper_id', $paper->id)->delete();
                $paper->delete();
            }
            if ($own || $erased) {
                $theirs[] = $paper->id;
            }
        }

        InvocationInput::redact($context, CreatePaper::class, ['personId' => $personIds], ['paper_id' => $theirs]);
        InvocationInput::redact($context, EditPaper::class, ['paperId' => $theirs]);
        foreach ($this->tenures->ofPersons($personIds) as $tenure) {
            /** @var list<string> $paperIds */
            $paperIds = Paper::query()->whereIn('job_id', $tenure->jobIds)->orderBy('id')->pluck('id')->all();
            InvocationInput::redact($context, CreatePaper::class, ['jobId' => $tenure->jobIds], during: $tenure->period);
            InvocationInput::redact($context, EditPaper::class, ['paperId' => $paperIds], during: $tenure->period);
        }
    }

    /**
     * Dokument u zakázky, která už patří jinému zákazníkovi: smaže jen verze se snímkem vymazaného.
     *
     * @param  non-empty-list<string>  $personIds
     * @return bool `false` = i poslední verze je psaná pro vymazaného, dokument se má smazat celý
     */
    private static function keepWithoutSnapshots(Paper $paper, array $personIds): bool
    {
        $latest = $paper->latestVersion();
        $snapshots = self::snapshotsOf($personIds)->where('paper_id', $paper->id);
        if ((clone $snapshots)->whereKey($latest->id)->exists()) {
            return false;
        }
        $snapshots->delete();

        return true;
    }

    /**
     * Verze, jejichž zákazníkem byl někdo z `$personIds`.
     *
     * @param  non-empty-list<string>  $personIds
     * @return Builder<PaperVersion>
     */
    private static function snapshotsOf(array $personIds): Builder
    {
        return PaperVersion::query()->whereIn('parties->customer->person_id', $personIds);
    }
}
