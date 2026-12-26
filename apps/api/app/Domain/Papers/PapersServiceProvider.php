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
use App\Domain\Papers\Formats\PaperFormat;
use App\Domain\Papers\Formats\PaperFormats;
use App\Domain\Papers\Formats\Pdf\PdfFormat;
use App\Domain\Papers\Formats\Word\WordFormat;
use App\Domain\Papers\Pdf\RenderWrittenPapers;
use App\Domain\Papers\PersonErasure\PapersErasureStep;
use App\Domain\Papers\PersonMerge\PapersMergeStep;
use App\Domain\Papers\Rechecks\StillCurrent\PaperStillCurrentRecheck;
use App\Domain\Papers\Sending\Outdated\OutdatedPaperNotices;
use App\Domain\Papers\Sending\PaperEmailAttachment;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Rooms\RoomsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul dokumentů (CONTEXT: Dokument, #2285): druhy bloků obsahu, formáty souborů (#2287), typy událostí a kroky výmazu a sloučení lidí (#2297).
 */
final class PapersServiceProvider extends ServiceProvider
{
    /** Druhy bloků obsahu ({@see PaperBlockType}) se registrují pod tímto tagem. */
    public const string BLOCK_TYPES = 'papers.block_types';

    /** Formáty souborů, do kterých se dokument vykreslí ({@see PaperFormat}), se registrují pod tímto tagem. */
    public const string FORMATS = 'papers.formats';

    public function register(): void
    {
        $this->app->tag([HeadingBlock::class, ParagraphBlock::class, ListBlock::class, TableBlock::class, PhotosBlock::class], self::BLOCK_TYPES);
        PaperBlockTypes::bind($this->app, self::BLOCK_TYPES);
        $this->app->tag([PdfFormat::class, WordFormat::class], self::FORMATS);
        PaperFormats::bind($this->app, self::FORMATS);
        $this->app->tag([PaperCreated::class, PaperEdited::class, PaperDiscarded::class], EventsServiceProvider::TYPES);
        // PDF dokumentu (#2286): render po založení a úpravě a soubor, který patří dokumentu.
        $this->app->tag([PaperPdfRendered::class, PaperPdfRenderFailed::class], EventsServiceProvider::TYPES);
        $this->app->tag([RenderWrittenPapers::class], EventsServiceProvider::CONSUMERS);
        $this->app->tag([PaperSubject::class], FilesServiceProvider::SUBJECTS);
        $this->app->tag([PaperPdfRetention::class], FilesServiceProvider::RETENTION_CLASSES);
        // Dokument v příloze e-mailu, se kterým jde zákazníkovi (#2288).
        $this->app->tag([PaperEmailAttachment::class], RoomsServiceProvider::TEMPLATE_ATTACHMENTS);
        // Dokument, který se po schválení změnil, neodejde a Bára to řekne (#2450).
        $this->app->tag([PaperStillCurrentRecheck::class], RoomsServiceProvider::RECHECKS);
        $this->app->tag([OutdatedPaperNotices::class], EventsServiceProvider::CONSUMERS);
        $this->app->tag([PapersErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
        $this->app->tag([PapersMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
    }
}
