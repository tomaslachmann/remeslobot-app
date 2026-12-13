<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Files\Conversion\ImageConverter;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Actions\RecordConversion;
use App\Domain\Files\Internal\Jobs\ConvertImageFile;
use App\Domain\Files\Internal\Storage\ObjectMissing;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Support\Database\SessionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Files\FileFixtures;
use Tests\Support\People;

/*
 * Převod obrázku na JPEG (#1961), okraje z review PR #1966: opakování a souběh. Kontrola virů je fake, fronta
 * synchronní, dekodéry skutečné, úložiště skutečné (souběh běží ve druhém procesu).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | týž originál nahraný znovu po převodu (ztracená odpověď) | týž soubor jako před převodem, nic nového; u jiného předmětu nový soubor |
 * | převod dá bajtově týž obsah jako originál | soubor vede na týž obsah, nic se nesmaže ani neosiří |
 * | pokus spadne po uložení JPEG, pokusy dojdou | dočasný soubor se zruší, zůstane originál a selhání |
 * | souběžné převody téhož snímku ve dvou formátech | druhý počká na první, oba vedou na týž JPEG |
 * | souběžné nahrání téhož originálu drží jeho zámek | zápis převodu počká, pak doběhne |
 * | zápis převodu po hotovém převodu (přehraný job) | nic se nezmění, přinesený dočasný soubor se zruší |
 * | APNG | převede se první snímek, originál se smaže |
 * | animované WebP | gd ho nepřečte: selhání převodu, originál zůstane |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    $this->company = Companies::create('Obklady Novák');
    $this->person = People::create($this->company, 'Jana Nováková', '+420602555111');
    $this->upload = fn (string $bytes, ?string $person = null): string => app(Files::class)
        ->storeIncoming(Actor::system($this->company->id), FileFixtures::stream($bytes), 'person', $person ?? $this->person, 'communication');
    $this->process = function (): void {
        foreach ([1, 2, 3] as $round) {
            test()->artisan('events:work', ['--once' => true])->assertSuccessful();
        }
    };
    $this->row = fn (string $id): array => CompanyContext::run($this->company->id, fn () => (array) DB::table('files')
        ->join('file_objects', 'file_objects.id', '=', 'files.object_id')->where('files.id', $id)
        ->first(['files.converted_at', 'files.conversion_failed_at', 'files.object_id', 'file_objects.mime', 'file_objects.storage_key']));
    $this->counts = fn (): array => CompanyContext::run($this->company->id, fn () => [DB::table('files')->count(), DB::table('file_objects')->count()]);
    $this->stored = function (string $key): bool {
        try {
            fclose(app(ObjectStore::class)->get($key));

            return true;
        } catch (ObjectMissing) {
            return false;
        }
    };
    $this->read = fn (string $id, ?string $person = null): string => FileFixtures::contents(app(Files::class)->read(Actor::system($this->company->id), $id, 'person', $person ?? $this->person));
    $this->jpeg = function (string $mime, string $bytes): string {
        $path = (string) tempnam(sys_get_temp_dir(), 'test-');
        file_put_contents($path, $bytes);
        try {
            return (string) app(ImageConverter::class)->toJpeg($mime, $path);
        } finally {
            unlink($path);
        }
    };
});

/** Obrázek 4 × 4 jedné barvy v daném formátu (WebP bezztrátově, ať dá stejné pixely jako PNG). */
function retryImage(string $format, array $rgb = [200, 30, 30]): string
{
    $image = imagecreatetruecolor(4, 4) ?: throw new RuntimeException('Obrázek nevznikl.');
    imagefilledrectangle($image, 0, 0, 3, 3, (int) imagecolorallocate($image, ...$rgb));
    ob_start();
    $format === 'webp' ? imagewebp($image, null, IMG_WEBP_LOSSLESS) : imagepng($image);

    return (string) ob_get_clean();
}

/** Bloky souboru PNG (typ => data) bez podpisu; IDAT spojené. */
function retryPngChunks(string $png): array
{
    $chunks = [];
    for ($offset = 8; $offset < strlen($png);) {
        $length = unpack('N', substr($png, $offset, 4))[1];
        $type = substr($png, $offset + 4, 4);
        $chunks[$type] = ($chunks[$type] ?? '').substr($png, $offset + 8, $length);
        $offset += 12 + $length;
    }

    return $chunks;
}

function retryChunk(string $type, string $data, bool $png = true): string
{
    return $png ? pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data))
        : $type.pack('V', strlen($data)).$data.(strlen($data) % 2 === 1 ? "\0" : '');
}

/** APNG 4 × 4 se dvěma snímky: první červený, druhý modrý. */
function retryApng(): string
{
    [$red, $blue] = [retryPngChunks(retryImage('png')), retryPngChunks(retryImage('png', [0, 0, 255]))];
    $frame = fn (int $sequence): string => pack('NNNNNnnCC', $sequence, 4, 4, 0, 0, 1, 1, 0, 0);

    return "\x89PNG\r\n\x1a\n".retryChunk('IHDR', $red['IHDR']).retryChunk('acTL', pack('NN', 2, 0)).retryChunk('fcTL', $frame(0))
        .retryChunk('IDAT', $red['IDAT']).retryChunk('fcTL', $frame(1)).retryChunk('fdAT', pack('N', 2).$blue['IDAT']).retryChunk('IEND', '');
}

/** Animované WebP 4 × 4 se dvěma snímky (VP8X s příznakem animace, ANIM, dva ANMF s bezztrátovým snímkem). */
function retryAnimatedWebp(): string
{
    $frame = substr(retryImage('webp'), 12);
    $size = "\x03\x00\x00\x03\x00\x00";
    $chunks = retryChunk('VP8X', "\x02\x00\x00\x00".$size, png: false).retryChunk('ANIM', "\0\0\0\0\0\0", png: false);
    foreach ([1, 2] as $index) {
        $chunks .= retryChunk('ANMF', "\0\0\0\0\0\0".$size."\x64\x00\x00\x00".$frame, png: false);
    }

    return 'RIFF'.pack('V', 4 + strlen($chunks)).'WEBP'.$chunks;
}

it('týž originál nahraný znovu po převodu vrátí týž soubor; u jiného předmětu vznikne nový', function () {
    $png = retryImage('png');
    $id = ($this->upload)($png);
    ($this->process)();
    $converted = ($this->row)($id);

    $again = ($this->upload)($png);
    ($this->process)();
    $other = ($this->upload)($png, People::create($this->company, 'Petr Novák', '+420602555222'));

    expect($converted['mime'])->toBe('image/jpeg')
        ->and($again)->toBe($id)
        ->and(($this->row)($id))->toBe($converted)
        ->and($other)->not->toBe($id)
        ->and(($this->counts)())->toBe([2, 2]);
});

it('převod, který dá bajtově týž obsah jako originál: soubor vede na týž obsah, nic se nesmaže ani neosiří', function () {
    // Pevný bod převodu: JPEG, jehož převod dá tytéž bajty (gd kóduje tutéž kvalitu deterministicky).
    $jpeg = ($this->jpeg)('image/png', retryImage('png'));
    for ($round = 0; $round < 5 && ($next = ($this->jpeg)('image/jpeg', $jpeg)) !== $jpeg; $round++) {
        $jpeg = $next;
    }
    $id = ($this->upload)($jpeg);
    $before = ($this->row)($id);

    ($this->process)();

    expect(($this->row)($id))->toMatchArray(['object_id' => $before['object_id'], 'conversion_failed_at' => null])
        ->and(($this->row)($id)['converted_at'])->not->toBeNull()
        ->and(($this->stored)($before['storage_key']))->toBeTrue()
        ->and(($this->read)($id))->toBe($jpeg)
        ->and(($this->counts)())->toBe([1, 1]);
});

it('pokus spadne po uložení JPEG: dočasný soubor se zruší; po vyčerpání pokusů zůstane originál a selhání', function () {
    Queue::fake([ConvertImageFile::class]);
    $png = retryImage('png');
    $id = ($this->upload)($png);
    ($this->process)();
    $owner = DB::connection(Connections::OWNER);
    $owner->unprepared(<<<'SQL'
        create or replace function test_break_conversion() returns trigger language plpgsql as $$
        begin
            raise exception 'Zápis převodu je v testu rozbitý.';
        end
        $$;
        create trigger test_break_conversion before update on files for each row when (new.converted_at is not null) execute function test_break_conversion();
        SQL);
    $this->beforeApplicationDestroyed(fn () => $owner->unprepared('drop trigger if exists test_break_conversion on files; drop function if exists test_break_conversion();'));
    $job = new ConvertImageFile($this->company->id, $id);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(QueryException::class, 'Zápis převodu je v testu rozbitý.');
    $afterAttempt = ($this->counts)();
    $job->failed(new RuntimeException('pokusy došly'));

    expect($afterAttempt)->toBe([1, 1])
        ->and(($this->row)($id))->toMatchArray(['converted_at' => null, 'mime' => 'image/png'])
        ->and(($this->row)($id)['conversion_failed_at'])->not->toBeNull()
        ->and(($this->read)($id))->toBe($png)
        ->and(($this->counts)())->toBe([1, 1]);
});

/**
 * Spustí převod souboru `$fileId` ve druhém procesu, zatímco test drží zámek `$scope`/`$key`; počká, až proces
 * na zámek čeká, pustí `$meanwhile` a zámek uvolní. Proces, který na zámek nečeká, test shodí.
 */
function retryConvertBehindLock(string $company, string $fileId, string $scope, string $key, Closure $meanwhile): Process
{
    return SessionLock::run($scope, $key, function () use ($company, $fileId, $meanwhile) {
        $child = AppProcess::start(<<<'PHP'
            Tests\Support\Files\FileFixtures::bindRetention();
            $app->call([new App\Domain\Files\Internal\Jobs\ConvertImageFile($argv[1], $argv[2]), 'handle']);
            PHP, [$company, $fileId]);
        $deadline = microtime(true) + 60;
        while ((int) DB::scalar("select count(*) from pg_locks where locktype = 'advisory' and not granted") === 0) {
            if (! $child->isRunning() || microtime(true) > $deadline) {
                $child->stop();
                throw new RuntimeException('Převod ve druhém procesu na zámek nečekal: '.$child->getErrorOutput());
            }
            usleep(50_000);
        }
        $meanwhile();

        return $child;
    });
}

it('souběžné převody téhož snímku ve dvou formátech: druhý počká na první a oba vedou na týž JPEG', function () {
    Queue::fake([ConvertImageFile::class]);
    $first = ($this->upload)(retryImage('webp'));
    $second = ($this->upload)(retryImage('png'));
    ($this->process)();
    $jpeg = ($this->jpeg)('image/png', retryImage('png'));
    $company = $this->company->id;

    // Test drží zámek výsledku: druhý proces převede a čeká; první převod běží mezitím tady (zámek je reentrantní).
    $child = retryConvertBehindLock($company, $second, 'file_conversion_result', $company.':'.hash('sha256', $jpeg),
        fn () => app()->call([new ConvertImageFile($company, $first), 'handle']));
    $child->wait();

    expect($child->isSuccessful())->toBeTrue($child->getErrorOutput())
        ->and(($this->row)($first)['object_id'])->toBe(($this->row)($second)['object_id'])
        ->and(($this->read)($second))->toBe($jpeg)
        ->and(($this->counts)())->toBe([2, 1]);
});

it('zápis převodu čeká na zámek obsahu originálu, který drží souběžné nahrání téhož obsahu', function () {
    Queue::fake([ConvertImageFile::class]);
    $png = retryImage('png');
    $id = ($this->upload)($png);
    ($this->process)();
    $company = $this->company->id;
    $during = null;

    $child = retryConvertBehindLock($company, $id, 'file_io', $company.':'.hash('sha256', $png), function () use ($id, &$during): void {
        $during = ($this->row)($id);
    });
    $child->wait();

    expect($child->isSuccessful())->toBeTrue($child->getErrorOutput())
        ->and($during)->toMatchArray(['converted_at' => null, 'mime' => 'image/png'])
        ->and(($this->row)($id)['mime'])->toBe('image/jpeg')
        ->and(($this->counts)())->toBe([1, 1]);
});

it('zápis převodu po hotovém převodu nic nezmění a přinesený dočasný soubor zruší', function () {
    $id = ($this->upload)(retryImage('png'));
    ($this->process)();
    $converted = ($this->row)($id);
    $system = Actor::system($this->company->id);
    $late = app(Files::class)->storeTrusted($system, FileFixtures::stream(($this->jpeg)('image/png', retryImage('png', [0, 0, 255]))), 'person', $this->person, 'communication');

    $result = app(Actions::class)->run($system, new RecordConversion($id, $late));

    expect($result->ok())->toBeTrue()
        ->and(($this->row)($id))->toBe($converted)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('files')->where('id', $late)->exists()))->toBeFalse();
});

it('APNG převede první snímek a originál smaže; animované WebP gd nepřečte a originál zůstane', function () {
    $apng = ($this->upload)(retryApng());
    $webp = ($this->upload)(retryAnimatedWebp());

    ($this->process)();

    $first = imagecreatefromstring(($this->read)($apng)) ?: throw new RuntimeException('JPEG nejde přečíst.');
    $pixel = imagecolorsforindex($first, (int) imagecolorat($first, 2, 2));
    expect(($this->row)($apng)['mime'])->toBe('image/jpeg')
        ->and([$pixel['red'] > 150, $pixel['blue'] < 100])->toBe([true, true])
        ->and(($this->row)($webp))->toMatchArray(['converted_at' => null, 'mime' => 'image/webp'])
        ->and(($this->row)($webp)['conversion_failed_at'])->not->toBeNull()
        ->and(($this->read)($webp))->toBe(retryAnimatedWebp())
        ->and(($this->counts)())->toBe([2, 2]);
});
