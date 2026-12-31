<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\EventConsumers;
use App\Domain\Exports\Actions\FinishExport;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\AnnounceExport;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\ExportParts;
use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Push\SendPush;
use App\Domain\Users\Actions\RegisterDevice;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Push\FakePushGateway;
use Tests\Support\Push\NotificationsGrant;

/*
 * Jak se řemeslník o exportu dozví (#71): oznámení s pushem a krok v deníku, obojí jednou i při opakované úloze.
 * Poskytovatel pushů je fake brána, nic se skutečně neodesílá.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    // Archivy má každý test ve své složce: části sady běží souběžně nad sdíleným úložištěm souborů.
    config(['files.root' => sys_get_temp_dir().'/company-export-'.Str::uuid7()]);
    Queue::fake();
    $this->ios = new FakePushGateway('ios');
    app()->instance(PushGateways::class, new PushGateways([$this->ios, new FakePushGateway('android')]));
    $this->company = Companies::create('Hájek podlahy');
    $this->userId = Proposals::tradesman($this->company);
    $device = (string) Str::uuid7();
    app(Actions::class)->run(Actor::user($this->userId), new RegisterDevice($device, 'ios', 'token-1'), 'device-'.$device);
    NotificationsGrant::give($this->company->id, $this->userId);
    app(EventConsumers::class)->run();
    $this->export = (string) app(Actions::class)->run(Actor::tradesman($this->company->id, $this->userId), new StartExport)->data['export_id'];
    $this->build = fn () => app()->call([new BuildExport($this->company->id, $this->export), 'handle']);
    $this->notices = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('subject_type', 'company_export')
        ->where('subject_id', $this->export)->pluck('payload')->map(fn (string $payload) => json_decode($payload, true)['text'])->all());
    $this->steps = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('assistant_steps')->orderBy('created_at')->pluck('result')
        ->map(fn (?string $result) => json_decode((string) $result, true))->all());
});

afterEach(fn () => File::deleteDirectory(config('files.root')));

/** Registr s jedinou částí, která do archivu zapíše, co řekne `$write`. */
function onlyExportPart(Closure $write): void
{
    app()->instance(ExportParts::class, new ExportParts([new class($write) implements ExportPart
    {
        public function __construct(private Closure $write) {}

        public function name(): string
        {
            return 'only';
        }

        public function title(): string
        {
            return 'Jediná část';
        }

        public function write(Actor $system, ExportArchive $archive): void
        {
            ($this->write)($archive);
        }
    }]));
}

/** Prvních `$times` zápisů oznámení spadne na databázi; transakce se vrátí. Vrátí počítadlo pokusů. */
function failingNotices(int $times): ArrayObject
{
    $attempts = new ArrayObject;
    DB::listen(function (QueryExecuted $query) use ($times, $attempts): void {
        if (str_starts_with($query->sql, 'insert into "proposals"')) {
            $attempts->append($query->sql);
            if (count($attempts) <= $times) {
                throw new RuntimeException('Databáze neodpovídá.');
            }
        }
    });

    return $attempts;
}

it('hotový export: jedno oznámení, push a krok v deníku toho, kdo o něj požádal, i když úloha běží znovu', function () {
    ($this->build)();
    ($this->build)();

    expect(($this->notices)())->toBe([AnnounceExport::READY])
        ->and(($this->steps)())->toEqual([['change' => 'data_exported', 'export_id' => $this->export]])
        ->and(DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', $this->company->id)->whereNotNull('step_id')->pluck('user_id')->all())->toBe([$this->userId]);

    app(EventConsumers::class)->run();
    foreach (Queue::pushed(SendPush::class) as $job) {
        app()->call([$job, 'handle']);
    }
    expect(array_map(fn (array $sent) => $sent['message']->body, $this->ios->sent))->toBe([AnnounceExport::READY]);
});

it('spadlé oznámení doplní další pokus, archiv se znovu neskládá', function () {
    // Dřívější pokus archiv dokončil a spadl před oznámením.
    app(Actions::class)->run(Actor::system($this->company->id), new FinishExport($this->export, now()->addDay()->toImmutable()));
    $written = 0;
    onlyExportPart(function () use (&$written): void {
        $written++;
    });

    ($this->build)();

    expect($written)->toBe(0)->and(($this->notices)())->toBe([AnnounceExport::READY]);
});

it('když v archivu něco chybí, oznámení řekne, kde je seznam', function () {
    onlyExportPart(fn (ExportArchive $archive) => $archive->missing('files/foto.jpg', 'Soubor nejde přečíst.'));

    ($this->build)();

    expect(($this->notices)())->toBe([AnnounceExport::READY.AnnounceExport::READY_INCOMPLETE]);
});

it('neúspěch: se stavem se zařadí úloha, která ho oznámí jednou, a krok v deníku nevznikne', function () {
    (new BuildExport($this->company->id, $this->export))->failed(new RuntimeException('disk'));

    expect(($this->notices)())->toBe([]);
    // První úlohu zařadil StartExport, druhou zápis neúspěchu.
    Queue::assertPushed(BuildExport::class, 2);

    ($this->build)();
    ($this->build)();

    expect(($this->notices)())->toBe([AnnounceExport::FAILED])->and(($this->steps)())->toBe([]);
});

it('hotový export, u kterého došly pokusy na oznámení, zůstane hotový: úloha se zařadí znovu, nejdéle den od založení', function () {
    Log::spy();
    $attempts = failingNotices(3);
    foreach (range(1, 3) as $attempt) {
        expect(fn () => ($this->build)())->toThrow(RuntimeException::class);
    }

    (new BuildExport($this->company->id, $this->export))->failed(new RuntimeException('oznámení'));

    expect(Queue::pushed(BuildExport::class, fn (BuildExport $job) => $job->delay !== null))->toHaveCount(1)
        ->and(($this->notices)())->toBe([]);
    ($this->build)();
    expect($attempts)->toHaveCount(4)->and(($this->notices)())->toBe([AnnounceExport::READY])->and(($this->steps)())->toHaveCount(1)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('company_exports')->value('state')))->toBe('ready');
    Log::shouldHaveReceived('error')->withArgs(fn (string $message) => str_contains($message, 'nepodařilo oznámit'))->once();
    Log::shouldNotHaveReceived('error', fn (string $message) => str_contains($message, 'nepodařilo složit'));

    $this->travel(25)->hours();
    (new BuildExport($this->company->id, $this->export))->failed(new RuntimeException('oznámení'));
    expect(Queue::pushed(BuildExport::class, fn (BuildExport $job) => $job->delay !== null))->toHaveCount(1);
});
