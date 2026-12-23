<?php

namespace App\Domain\Papers\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Papers\Content\PaperContent;
use App\Domain\Papers\Events\PaperEdited;
use App\Domain\Papers\Paper;
use App\Domain\Papers\PaperOwner;
use App\Domain\Papers\PaperVersion;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Upraví rozepsaný dokument: zapíše další verzi, dosavadní zůstane beze změny (#2285). Neposlaná část (`null`) se
 * opíše z poslední verze; poslané bloky nahradí všechny dosavadní a ponechaný blok si drží své `id`. Stejný obsah není
 * změna a novou verzi nezaloží.
 */
final readonly class EditPaper implements CustomerNever, ExpectsVersion, FreeForUser
{
    /** Kódy měnitelných částí v události ({@see PaperContent::changedFrom()}). */
    public const array FIELDS = ['title', 'blocks', 'signers'];

    /**
     * @param  list<array<string, mixed>>|null  $blocks
     * @param  list<string>|null  $signers
     */
    public function __construct(
        public string $paperId,
        public int $expectedVersion,
        public ?string $title = null,
        public ?array $blocks = null,
        public ?array $signers = null,
    ) {}

    /**
     * @throws Rejection zahozený nebo zamčený dokument, nic k úpravě, obsah mimo meze, vymazaný nebo sloučený člověk
     * @throws ConflictException dokument má jinou verzi, než volající viděl
     * @throws ModelNotFoundException cizí nebo neexistující dokument (404)
     */
    public function handle(ActionContext $context): array
    {
        // Člověk a zakázka se zamykají před dokumentem; změnu vazby mezi čtením a zámkem zachytí verze.
        $seen = AggregateLookup::find(Paper::class, $this->paperId);
        $owner = PaperOwner::lock($seen->job_id, $seen->person_id);
        $paper = Paper::forChange($this->paperId, $this->expectedVersion);
        if ($this->title === null && $this->blocks === null && $this->signers === null) {
            throw new Rejection('nothing_to_edit', 'Pošli aspoň jednu část dokumentu: '.implode(', ', self::FIELDS).'.');
        }
        $latest = $paper->latestVersion();
        $content = PaperContent::checked($this->title ?? $latest->title, $this->blocks ?? $latest->content, $this->signers ?? $latest->signers, $owner->jobId, $latest);
        $changes = $content->changedFrom($latest);
        if ($changes === []) {
            return ['paper_id' => $paper->id, 'version' => $paper->version, 'number' => $latest->number, 'unchanged' => true];
        }
        $version = PaperVersion::write($context, $paper, $owner, $content, $latest);
        $paper->fill(['title' => $content->title])->save();
        AggregateVersion::advance($paper, $this->expectedVersion);

        return [...$paper->recorded($context, PaperEdited::class, [
            'number' => $version->number, 'fields' => $changes, 'block_count' => count($content->blocks),
        ]), 'number' => $version->number, 'unchanged' => false];
    }
}
