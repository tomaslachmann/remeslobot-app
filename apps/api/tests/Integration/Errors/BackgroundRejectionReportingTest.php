<?php

use App\Domain\Actions\Actor;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\FilesServiceProvider;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Retention\RetentionClasses;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Errors\RejectingJob;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Files\Retention\UndecidedRetention;
use Tests\Support\People;

/*
 * Hlášení mimo HTTP (#356): ve frontě a v příkazech nese `Rejection` selhání systému, které
 * žádný klient neopraví, takže se hlásí jako každá jiná chyba. Potlačené je jen odmítnutí
 * vykreslené jako 422 (RejectionReportingTest).
 */

uses(CleanDatabase::class);

it('odmítnutí, které unikne z jobu ve frontě, worker nahlásí', function () {
    Exceptions::fake();
    Queue::connection('database')->push(new RejectingJob);

    app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(maxTries: 1));

    Exceptions::assertReported(fn (FileRejected $error) => $error->reasonCode === FileRejected::INVALID_SCAN);
});

it('odmítnutí, které unikne z příkazu, se nahlásí', function () {
    $kernel = app(Kernel::class);
    $kernel->registerCommand(new ClosureCommand('test:rejecting', fn () => throw new FileRejected(FileRejected::INVALID_SCAN, 'Kontrolovat lze jen dokončený soubor.')));
    Exceptions::fake();

    // Jako `php artisan test:rejecting` ze scheduleru: výjimku hlásí konzolový kernel.
    $status = $kernel->handle(new ArrayInput(['command' => 'test:rejecting']), new BufferedOutput);

    expect($status)->toBe(1);
    Exceptions::assertReported(fn (FileRejected $error) => $error->reasonCode === FileRejected::INVALID_SCAN);
});

it('files:recover nahlásí odmítnutí z obnovy a pokus odloží', function () {
    app()->tag([UndecidedRetention::class], FilesServiceProvider::RETENTION_CLASSES);
    app()->forgetInstance(RetentionClasses::class);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$company] = Companies::two();
    $person = People::create($company, 'Jana', '+420777123456');
    $file = app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png()), 'person', $person, 'undecided');
    // Výmaz přerušený pádem procesu, který retenční třída nedovolí dokončit: obnova ho odmítne.
    DB::connection('pgsql_owner')->table('file_objects')->where('company_id', $company->id)
        ->update(['status' => 'deleting', 'deleted_file_id' => $file, 'updated_at' => now()->subHour()]);
    Exceptions::fake();

    test()->artisan('files:recover', ['--minutes' => 1])->assertExitCode(0);

    Exceptions::assertReported(fn (FileRejected $error) => $error->reasonCode === FileRejected::RETENTION_UNDECIDED);
    expect(DB::connection('pgsql_owner')->table('file_objects')->where('company_id', $company->id)->value('recovery_attempts'))->toBe(1);
});
