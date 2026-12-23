<?php

namespace App\Domain\Papers;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Files\FilesServiceProvider;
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
use App\Domain\Papers\Events\PaperPdfRendered;
use App\Domain\Papers\Events\PaperPdfRenderFailed;
use App\Domain\Papers\Files\Retention\PaperPdfRetention;
use App\Domain\Papers\Files\Subject\PaperSubject;
use App\Domain\Papers\Pdf\RenderWrittenPapers;
use Illuminate\Support\ServiceProvider;

/**
 * Modul dokumentů (CONTEXT: Dokument, #2285): druhy bloků obsahu a typy událostí.
 *
 * TODO(#2297): krok výmazu člověka (`PeopleServiceProvider::ERASURE_STEPS`, i zahozené dokumenty a jejich verze), krok
 * sloučení lidí (`PeopleServiceProvider::MERGE_STEPS`, `papers.person_id`) a redakce vstupů `CreatePaper` a `EditPaper` podle `personalInput()`
 * (příkaz verze je `paper_versions.invocation_id`). Musí být dřív, než dokument založí Bára (#2286).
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
        // PDF dokumentu (#2286): render po založení a úpravě a soubor, který patří dokumentu.
        $this->app->tag([PaperPdfRendered::class, PaperPdfRenderFailed::class], EventsServiceProvider::TYPES);
        $this->app->tag([RenderWrittenPapers::class], EventsServiceProvider::CONSUMERS);
        $this->app->tag([PaperSubject::class], FilesServiceProvider::SUBJECTS);
        $this->app->tag([PaperPdfRetention::class], FilesServiceProvider::RETENTION_CLASSES);
    }
}
