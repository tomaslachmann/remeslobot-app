<?php

namespace App\Domain\Papers;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Papers\Content\Blocks\Heading\HeadingBlock;
use App\Domain\Papers\Content\Blocks\List\ListBlock;
use App\Domain\Papers\Content\Blocks\PaperBlockType;
use App\Domain\Papers\Content\Blocks\PaperBlockTypes;
use App\Domain\Papers\Content\Blocks\Paragraph\ParagraphBlock;
use App\Domain\Papers\Content\Blocks\Photos\PhotosBlock;
use App\Domain\Papers\Content\Blocks\Table\TableBlock;
use App\Domain\Papers\Events\PaperCreated;
use App\Domain\Papers\Events\PaperDiscarded;
use App\Domain\Papers\Events\PaperEdited;
use App\Domain\Papers\PersonErasure\PapersErasureStep;
use App\Domain\Papers\PersonMerge\PapersMergeStep;
use App\Domain\People\PeopleServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul dokumentů (CONTEXT: Dokument, #2285): druhy bloků obsahu, typy událostí a kroky výmazu a sloučení lidí (#2297).
 */
final class PapersServiceProvider extends ServiceProvider
{
    /** Druhy bloků obsahu ({@see PaperBlockType}) se registrují pod tímto tagem. */
    public const string BLOCK_TYPES = 'papers.block_types';

    public function register(): void
    {
        $this->app->tag([HeadingBlock::class, ParagraphBlock::class, ListBlock::class, TableBlock::class, PhotosBlock::class], self::BLOCK_TYPES);
        PaperBlockTypes::bind($this->app, self::BLOCK_TYPES);
        $this->app->tag([PaperCreated::class, PaperEdited::class, PaperDiscarded::class], EventsServiceProvider::TYPES);
        $this->app->tag([PapersErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
        $this->app->tag([PapersMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
    }
}
