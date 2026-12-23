<?php

namespace App\Domain\Files;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Files\Consumers\ConvertScannedImages;
use App\Domain\Files\Consumers\NotifyScanResults;
use App\Domain\Files\Consumers\ScanStoredFiles;
use App\Domain\Files\Content\ContentFormats;
use App\Domain\Files\Content\Formats\Audio\Aac;
use App\Domain\Files\Content\Formats\Audio\M4a;
use App\Domain\Files\Content\Formats\Audio\Mp3;
use App\Domain\Files\Content\Formats\Audio\OggOpus;
use App\Domain\Files\Content\Formats\Audio\Wav;
use App\Domain\Files\Content\Formats\Document\Isdoc;
use App\Domain\Files\Content\Formats\Document\Office\Docx;
use App\Domain\Files\Content\Formats\Document\Office\LegacyOffice;
use App\Domain\Files\Content\Formats\Document\Office\Xlsx;
use App\Domain\Files\Content\Formats\Document\Pdf;
use App\Domain\Files\Content\Formats\Image\Heic;
use App\Domain\Files\Content\Formats\Image\Jpeg;
use App\Domain\Files\Content\Formats\Image\Png;
use App\Domain\Files\Content\Formats\Image\Webp;
use App\Domain\Files\Content\Formats\Video\Mov;
use App\Domain\Files\Content\Formats\Video\Mp4;
use App\Domain\Files\Conversion\Decoders\Gd\GdDecoder;
use App\Domain\Files\Conversion\Decoders\Heif\HeifDecoder;
use App\Domain\Files\Conversion\ImageDecoders;
use App\Domain\Files\Events\AttachmentAdded;
use App\Domain\Files\Events\AttachmentRemoved;
use App\Domain\Files\Events\FileConversionFailed;
use App\Domain\Files\Events\FileDeleted;
use App\Domain\Files\Events\FileScanned;
use App\Domain\Files\Events\FileStored;
use App\Domain\Files\Internal\RecoverCommand;
use App\Domain\Files\Internal\Storage\LocalObjectStore;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Reading\Excel\ExcelReader;
use App\Domain\Files\Reading\FileReaders;
use App\Domain\Files\Reading\Pdf\PdfReader;
use App\Domain\Files\Reading\Word\WordReader;
use App\Domain\Files\Retention\RetentionClasses;
use App\Domain\Files\Scanning\Scanners\ClamAv\ClamAvScanner;
use App\Domain\Files\Scanning\Scanners\Fake\FakeScanner;
use App\Domain\Files\Scanning\VirusScanner;
use App\Domain\Files\Scanning\VirusScanners;
use App\Domain\Files\Subjects\Company\CompanySubject;
use App\Domain\Files\Subjects\FileSubjectTypes;
use App\Domain\Files\Subjects\Job\JobSubject;
use App\Domain\Files\Subjects\Message\MessageSubject;
use App\Domain\Files\Subjects\Person\PersonSubject;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use LogicException;

final class FilesServiceProvider extends ServiceProvider
{
    public const string FORMATS = 'files.formats';

    public const string SUBJECTS = 'files.subjects';

    public const string RETENTION_CLASSES = 'files.retention_classes';

    /** Dekodéry obrázků pro převod na JPEG (#1961) se registrují pod tímto tagem. */
    public const string IMAGE_DECODERS = 'files.image_decoders';

    /** Čtečky textu z dokumentů pro model (#2284) se registrují pod tímto tagem. */
    public const string READERS = 'files.readers';

    /** Adaptéry antivirové kontroly (#160) se registrují pod tímto tagem. */
    public const string SCANNERS = 'files.scanners';

    public function boot(): void
    {
        if (! in_array('FILE_STORAGE_ROOT', ServeCommand::$passthroughVariables, true)) {
            ServeCommand::$passthroughVariables[] = 'FILE_STORAGE_ROOT';
        }
        if ($this->app->runningInConsole()) {
            $this->commands([RecoverCommand::class]);
        }
        if (! $this->app->environment('testing')) {
            // Chybějící nebo veřejný kořen i fake kontrola virů mimo vývoj zastaví proces už při startu.
            $this->app->make(ObjectStore::class);
            $this->app->make(VirusScanner::class);
        }
    }

    public function register(): void
    {
        $this->app->tag([M4a::class, Jpeg::class, Png::class, Heic::class, Webp::class, Pdf::class, Isdoc::class, Docx::class, Xlsx::class, LegacyOffice::class, Mp3::class, OggOpus::class, Aac::class, Wav::class, Mp4::class, Mov::class], self::FORMATS);
        ContentFormats::bind($this->app, self::FORMATS);
        $this->app->tag([FileStored::class, FileScanned::class, FileDeleted::class, AttachmentAdded::class, AttachmentRemoved::class, FileConversionFailed::class], EventsServiceProvider::TYPES);
        $this->app->tag([CompanySubject::class, PersonSubject::class, JobSubject::class, MessageSubject::class], self::SUBJECTS);
        FileSubjectTypes::bind($this->app, self::SUBJECTS);
        RetentionClasses::bind($this->app, self::RETENTION_CLASSES);

        // Jedna instance fake kontroly: test v ní nasimuluje výpadek.
        $this->app->singleton(FakeScanner::class);
        $this->app->tag([ClamAvScanner::class, FakeScanner::class], self::SCANNERS);
        VirusScanners::bind($this->app, self::SCANNERS);
        $this->app->bind(VirusScanner::class, function (Application $app): VirusScanner {
            $scanner = $app->make(VirusScanners::class)->get(Config::string('files.scanner'));
            // Fake kontrola pustí jako čisté všechno kromě testovacích řetězců: jen pro testy a vývoj.
            if ($scanner instanceof FakeScanner && ! $app->environment(['testing', 'local'])) {
                throw new LogicException('Fake kontrolu virů (FILES_SCANNER=fake) jde použít jen v testech a lokálním vývoji.');
            }

            return $scanner;
        });
        $this->app->tag([GdDecoder::class, HeifDecoder::class], self::IMAGE_DECODERS);
        ImageDecoders::bind($this->app, self::IMAGE_DECODERS);
        $this->app->tag([WordReader::class, ExcelReader::class, PdfReader::class], self::READERS);
        FileReaders::bind($this->app, self::READERS);
        $this->app->tag([ScanStoredFiles::class, NotifyScanResults::class, ConvertScannedImages::class], EventsServiceProvider::CONSUMERS);

        $this->app->singleton(ObjectStore::class, function () {
            $root = Config::get('files.root');
            if (! is_string($root) || $root === '' || ! str_starts_with($root, '/')) {
                throw new LogicException('FILE_STORAGE_ROOT musí být absolutní cesta k soukromému disku.');
            }
            // Souběžné procesy můžou kořen zakládat zároveň: neúspěch mkdir rozhodne až is_dir.
            if (! is_dir($root) && ! @mkdir($root, 0700, true) && ! is_dir($root)) {
                throw new LogicException('Úložiště souborů nelze vytvořit.');
            }
            $resolved = realpath($root);
            $public = realpath(public_path());
            $publicStorage = realpath(storage_path('app/public'));
            if ($resolved === false || $resolved === '/' || ($public !== false && ($resolved === $public || str_starts_with($resolved, $public.'/')))
                || ($publicStorage !== false && ($resolved === $publicStorage || str_starts_with($resolved, $publicStorage.'/')))) {
                throw new LogicException('Úložiště souborů musí být mimo veřejné adresáře.');
            }

            return new LocalObjectStore($resolved);
        });
    }
}
