<?php

namespace App\Domain\Papers\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\InvocationInput;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Events\PaperEdited;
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
 * Zakázka mohla mezitím přejít na jiného zákazníka (`ChangeJobCustomer`): její nezamčený dokument zůstane, zmizí z něj
 * jen verze se snímkem vymazaného. Je-li taková i poslední, zapíše se napřed další se stejným obsahem a dnešním zákazníkem;
 * zahozený dokument další verzi nedostane, takže se smaže celý.
 *
 * Název a bloky zmizí i ze vstupů příkazů všech dotčených dokumentů, i zamčených a i odmítnutých pokusů (#1570); z textu
 * nejde poznat, komu patřil. Úpravu už smazaného dokumentu uloží bez textu {@see InvocationInput::afterRefusal()}.
 *
 * Zámky: člověk → zakázka → dokument, stejně jako u zápisu ({@see PaperOwner}), takže souběžná úprava počká a odmítne se.
 *
 * Fotky v blocích jsou jen odkazy na soubory zakázky, zprávy nebo firmy a vlastní soubor dokument zatím nemá.
 * TODO(#2286): PDF dokumentu smaž tady i s řádky `paper_renders`, záznam i obsah v úložišti.
 */
final readonly class PapersErasureStep implements ErasureStep
{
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
        foreach ($papers as $paper) {
            if ($paper->locked_at !== null) {
                continue;
            }
            $own = in_array($paper->person_id, $personIds, true) || in_array($paper->job_id, $jobIds, true);
            if ($own || ! self::keepWithoutSnapshots($context, $paper, $personIds)) {
                PaperVersion::query()->where('paper_id', $paper->id)->delete();
                $paper->delete();
            }
        }

        $paperIds = array_values($papers->map(fn (Paper $paper): string => $paper->id)->all());
        InvocationInput::redact($context, CreatePaper::class, ['jobId' => $jobIds, 'personId' => $personIds], ['paper_id' => $paperIds]);
        InvocationInput::redact($context, EditPaper::class, ['paperId' => $paperIds]);
    }

    /**
     * Dokument u zakázky, která už patří jinému zákazníkovi: smaže jen verze se snímkem vymazaného.
     *
     * @param  non-empty-list<string>  $personIds
     * @return bool `false` = zbýt nemá co, dokument se má smazat celý
     */
    private static function keepWithoutSnapshots(ActionContext $context, Paper $paper, array $personIds): bool
    {
        $latest = $paper->latestVersion();
        $snapshots = self::snapshotsOf($personIds)->where('paper_id', $paper->id);
        if ((clone $snapshots)->whereKey($latest->id)->exists()) {
            if ($paper->job_id === null || $paper->discarded_at !== null) {
                return false;
            }
            $version = $latest->restated($context, PaperOwner::ofJobNow($paper->job_id)->parties());
            AggregateVersion::advance($paper, $paper->version);
            $paper->recorded($context, PaperEdited::class, ['number' => $version->number, 'fields' => ['parties'], 'block_count' => count($version->content)]);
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
