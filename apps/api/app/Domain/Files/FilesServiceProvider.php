<?php

namespace App\Domain\Files;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Files\Events\AttachmentAdded;
use App\Domain\Files\Events\AttachmentRemoved;
use App\Domain\Files\Events\FileDeleted;
use App\Domain\Files\Events\FileScanned;
use App\Domain\Files\Events\FileStored;
use App\Domain\Files\Internal\RecoverCommand;
use App\Domain\Files\Internal\Storage\LocalObjectStore;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Retention\RetentionClasses;
use App\Domain\Files\Subjects\Company\CompanySubject;
use App\Domain\Files\Subjects\FileSubjectTypes;
use App\Domain\Files\Subjects\Job\JobSubject;
use App\Domain\Files\Subjects\Message\MessageSubject;
use App\Domain\Files\Subjects\Person\PersonSubject;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use LogicException;

final class FilesServiceProvider extends ServiceProvider
{
    public const string SUBJECTS = 'files.subjects';

    public const string RETENTION_CLASSES = 'files.retention_classes';

    public function boot(): void
    {
        if (! in_array('FILE_STORAGE_ROOT', ServeCommand::$passthroughVariables, true)) {
            ServeCommand::$passthroughVariables[] = 'FILE_STORAGE_ROOT';
        }
        if ($this->app->runningInConsole()) {
            $this->commands([RecoverCommand::class]);
        }
        if (! $this->app->environment('testing')) {
            // Chybějící nebo veřejný kořen musí zastavit proces už při startu.
            $this->app->make(ObjectStore::class);
        }
    }

    public function register(): void
    {
        $this->app->tag([FileStored::class, FileScanned::class, FileDeleted::class, AttachmentAdded::class, AttachmentRemoved::class], EventsServiceProvider::TYPES);
        $this->app->tag([CompanySubject::class, PersonSubject::class, JobSubject::class, MessageSubject::class], self::SUBJECTS);
        FileSubjectTypes::bind($this->app, self::SUBJECTS);
        RetentionClasses::bind($this->app, self::RETENTION_CLASSES);

        $this->app->singleton(ObjectStore::class, function () {
            $root = Config::get('files.root');
            if (! is_string($root) || $root === '' || ! str_starts_with($root, '/')) {
                throw new LogicException('FILE_STORAGE_ROOT musí být absolutní cesta k soukromému disku.');
            }
            if (! is_dir($root) && ! mkdir($root, 0700, true) && ! is_dir($root)) {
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
