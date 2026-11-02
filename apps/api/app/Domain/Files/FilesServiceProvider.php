<?php

namespace App\Domain\Files;

use App\Domain\Files\Internal\Storage\LocalObjectStore;
use App\Domain\Files\Internal\Storage\ObjectStore;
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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use LogicException;

final class FilesServiceProvider extends ServiceProvider
{
    public const string SUBJECTS = 'files.subjects';

    /** Adaptéry kontroly virů (#160) se registrují pod tímto tagem. */
    public const string SCANNERS = 'files.scanners';

    public function register(): void
    {
        $this->app->tag([CompanySubject::class, PersonSubject::class, JobSubject::class, MessageSubject::class], self::SUBJECTS);
        FileSubjectTypes::bind($this->app, self::SUBJECTS);

        // Jedna instance fake kontroly: test v ní nasimuluje výpadek.
        $this->app->singleton(FakeScanner::class);
        $this->app->tag([ClamAvScanner::class, FakeScanner::class], self::SCANNERS);
        VirusScanners::bind($this->app, self::SCANNERS);
        $this->app->bind(VirusScanner::class, function (Application $app): VirusScanner {
            $scanner = config('files.scanner');

            return $app->make(VirusScanners::class)->get(is_string($scanner) ? $scanner : '');
        });

        $this->app->singleton(ObjectStore::class, function () {
            if (! app()->environment(['local', 'testing'])) {
                throw new LogicException('Produkční úložiště souborů zatím není nakonfigurováno.');
            }

            return new LocalObjectStore(Storage::build(['driver' => 'local', 'root' => storage_path('file-objects'), 'throw' => true]));
        });
    }
}
