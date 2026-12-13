<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Files\Conversion\ImageConverter;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ConvertImageFile;
use App\Domain\Files\Internal\Storage\ObjectMissing;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\StoredFiles;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\People;

/*
 * Převod nahraných obrázků na jeden formát pro PDF (#1961): po čisté kontrole virů vede tentýž soubor na JPEG
 * s delší stranou nejvýš 2560 px a původní obsah se smaže (rozhodnutí zakladatele 13. 12.). Kontrola virů je fake,
 * fronta synchronní (phpunit.xml), dekodéry skutečné (gd a `heif-dec` v obrazu API i v CI).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | HEIC z iPhonu prošel kontrolou | tentýž soubor (ID, předmět, třída uchování) vede na JPEG, původní obsah v úložišti ani v databázi není |
 * | pád mezi zápisem převodu a smazáním originálu | čtení dává JPEG; opakovaný job nic nezmění, obnova (`files:recover`) originál smaže |
 * | pád mezi uložením JPEG a zápisem převodu | opakovaný job použije uložený JPEG, dočasný soubor nezůstane |
 * | druhý (souběžný nebo přehraný) job | nic nezmění, nevznikne nic navíc |
 * | týž originál u dvou předmětů (sdílený obsah) | obsah se smaže až po převodu obou, oba vedou na týž JPEG |
 * | tentýž obrázek ve dvou formátech u předmětu (stejný JPEG) | oba soubory vedou na týž JPEG |
 * | velký JPEG | zmenšený na 2560 px delší strany |
 * | JPEG s orientací EXIF 1–8 | výsledek otočený a zrcadlený podle orientace (barevné rohy na svém místě) |
 * | HEIC, jehož hlavička hlásí víc než 50 Mpx | odmítne se před dekódováním (`heif-dec` se nespustí), selhání |
 * | `heif-dec` | běží s omezeným adresním prostorem (`prlimit`, 2 GiB) |
 * | PNG s průhledností | JPEG s bílým pozadím |
 * | poškozený obrázek | originál zůstane, jedna událost `file.conversion_failed`; opakovaný job nic nepřidá |
 * | výpadek prostředí, pokusy došly | totéž: selhání a jedna událost |
 * | soubor čeká na kontrolu virů | nepřevádí se a na převod nečeká |
 * | PDF, systémový soubor | nepřevádí se |
 * | paměť | mez PHP se po převodu vrátí |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    $this->store = new MemoryObjectStore;
    app()->instance(ObjectStore::class, $this->store);
    $this->company = Companies::create('Obklady Novák');
    $this->person = People::create($this->company, 'Jana Nováková', '+420602555111');
    $this->upload = fn (string $bytes): string => app(Files::class)
        ->storeIncoming(Actor::system($this->company->id), FileFixtures::stream($bytes), 'person', $this->person, 'communication');
    // Konzumenti logu: kontrola virů (synchronní fronta), pak převod po čistém výsledku.
    $this->process = function (): void {
        foreach ([1, 2, 3] as $round) {
            test()->artisan('events:work', ['--once' => true])->assertSuccessful();
        }
    };
    $this->row = fn (string $id): array => CompanyContext::run($this->company->id, fn () => (array) DB::table('files')
        ->join('file_objects', 'file_objects.id', '=', 'files.object_id')->where('files.id', $id)
        ->first(['files.converted_at', 'files.conversion_failed_at', 'files.subject_type', 'files.subject_id', 'files.retention_class', 'files.origin', 'files.object_id', 'file_objects.mime', 'file_objects.storage_key']));
    // Stav úložiště: řádky souborů a objektů firmy a jestli klíč v úložišti ještě je.
    $this->counts = fn (): array => CompanyContext::run($this->company->id, fn () => [DB::table('files')->count(), DB::table('file_objects')->count()]);
    $this->stored = function (string $key): bool {
        try {
            fclose($this->store->get($key));

            return true;
        } catch (ObjectMissing) {
            return false;
        }
    };
    $this->read = fn (string $id): string => FileFixtures::contents(app(Files::class)->read(Actor::system($this->company->id), $id, 'person', $this->person));
    $this->failures = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('domain_events')
        ->where('type', 'file.conversion_failed')->pluck('aggregate_id')->all());
});

function conversionImage(int $width, int $height, bool $transparent = false): GdImage
{
    $image = imagecreatetruecolor($width, $height) ?: throw new RuntimeException('Obrázek nevznikl.');
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocatealpha($image, 200, 30, 30, $transparent ? 127 : 0));

    return $image;
}

function conversionEncoded(GdImage $image, string $format): string
{
    ob_start();
    $format === 'png' ? imagepng($image) : imagejpeg($image, null, 90);

    return (string) ob_get_clean();
}

/** JPEG 40 × 20 se čtyřmi barevnými kvadranty a blokem EXIF, jehož jedinou položkou je orientace (TIFF big-endian). */
function conversionJpegWithOrientation(int $orientation): string
{
    $tiff = "MM\x00\x2A".pack('N', 8).pack('n', 1).pack('nnNnn', 0x0112, 3, 1, $orientation, 0).pack('N', 0);
    $exif = "Exif\0\0".$tiff;
    $image = conversionImage(40, 20);
    foreach ([[0, 0, [255, 0, 0]], [20, 0, [0, 255, 0]], [0, 10, [0, 0, 255]], [20, 10, [255, 255, 0]]] as [$x, $y, [$red, $green, $blue]]) {
        imagefilledrectangle($image, $x, $y, $x + 19, $y + 9, (int) imagecolorallocate($image, $red, $green, $blue));
    }
    $jpeg = conversionEncoded($image, 'jpeg');

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
}

/** Barvy rohů obrázku (levý horní, pravý horní, levý dolní, pravý dolní) jako písmena r, g, b, y. */
function conversionCorners(string $jpeg): string
{
    $image = imagecreatefromstring($jpeg) ?: throw new RuntimeException('JPEG nejde přečíst.');
    [$width, $height] = [imagesx($image), imagesy($image)];
    $corners = '';
    foreach ([[3, 3], [$width - 4, 3], [3, $height - 4], [$width - 4, $height - 4]] as [$x, $y]) {
        $pixel = imagecolorsforindex($image, (int) imagecolorat($image, $x, $y));
        $corners .= ['100' => 'r', '010' => 'g', '001' => 'b', '110' => 'y'][($pixel['red'] > 127 ? '1' : '0').($pixel['green'] > 127 ? '1' : '0').($pixel['blue'] > 127 ? '1' : '0')] ?? '?';
    }

    return $corners;
}

it('HEIC z iPhonu po čisté kontrole: tentýž soubor vede na JPEG, původní obsah se smaže z úložiště i databáze', function () {
    $heic = (string) file_get_contents(base_path('tests/Fixtures/Files/photo.heic'));
    $id = ($this->upload)($heic);
    $before = ($this->row)($id);

    ($this->process)();

    $after = ($this->row)($id);
    $jpeg = ($this->read)($id);
    expect($after)->toMatchArray([
        'mime' => 'image/jpeg', 'origin' => 'incoming', 'subject_type' => 'person', 'subject_id' => $this->person,
        'retention_class' => 'communication', 'conversion_failed_at' => null,
    ])
        ->and($after['converted_at'])->not->toBeNull()
        ->and(array_slice(getimagesizefromstring($jpeg) ?: [], 0, 3))->toBe([80, 60, IMAGETYPE_JPEG])
        ->and(($this->stored)($before['storage_key']))->toBeFalse()
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('file_objects')->where('id', $before['object_id'])->exists()))->toBeFalse()
        ->and(($this->counts)())->toBe([1, 1])
        ->and(CompanyContext::run($this->company->id, fn () => StoredFiles::awaitsConversion($id)))->toBeFalse()
        ->and(($this->failures)())->toBe([]);
});

it('pád mezi zápisem převodu a smazáním originálu: čtení dává JPEG, opakovaný job nic nezmění, obnova originál smaže', function () {
    Queue::fake([ConvertImageFile::class]);
    $id = ($this->upload)(conversionEncoded(conversionImage(30, 20, transparent: true), 'png'));
    ($this->process)();
    $before = ($this->row)($id);
    // Úložiště, které při mazání spadne (pád procesu po potvrzení zápisu převodu).
    $failing = new class($this->store) implements ObjectStore
    {
        public function __construct(private MemoryObjectStore $inner) {}

        public function put(string $key, mixed $contents): void
        {
            $this->inner->put($key, $contents);
        }

        public function get(string $key): mixed
        {
            return $this->inner->get($key);
        }

        public function delete(string $key): void
        {
            throw new RuntimeException('Pád procesu.');
        }

        public function cleanupTemporaryFiles(int $olderThan, int $limit = 500): int
        {
            return 0;
        }
    };
    app()->forgetInstance(Files::class);
    app()->instance(ObjectStore::class, $failing);
    $job = new ConvertImageFile($this->company->id, $id);
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'Pád procesu.');
    $crashed = [($this->row)($id)['mime'], ($this->read)($id), ($this->stored)($before['storage_key'])];

    app()->instance(ObjectStore::class, $this->store);
    app()->forgetInstance(Files::class);
    app()->call([$job, 'handle']);
    $retried = [($this->stored)($before['storage_key']), ($this->counts)()];
    app(Files::class)->recover(Actor::system($this->company->id), $before['object_id']);

    expect($crashed[0])->toBe('image/jpeg')
        ->and(getimagesizefromstring($crashed[1])[2] ?? null)->toBe(IMAGETYPE_JPEG)
        ->and($crashed[2])->toBeTrue()
        ->and($retried)->toBe([true, [1, 2]])
        ->and(($this->stored)($before['storage_key']))->toBeFalse()
        ->and(($this->counts)())->toBe([1, 1])
        ->and(($this->failures)())->toBe([]);
});

it('pád mezi uložením JPEG a zápisem převodu: opakovaný job použije uložený JPEG; druhý job nic nezmění', function () {
    Queue::fake([ConvertImageFile::class]);
    $png = conversionEncoded(conversionImage(30, 20), 'png');
    $id = ($this->upload)($png);
    ($this->process)();
    // JPEG uložený jako dočasný systémový soubor před pádem (převod je deterministický).
    $path = tempnam(sys_get_temp_dir(), 'test-');
    file_put_contents((string) $path, $png);
    $jpeg = (string) app(ImageConverter::class)->toJpeg('image/png', (string) $path);
    unlink((string) $path);
    $temporary = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream($jpeg), 'person', $this->person, 'communication');
    $job = new ConvertImageFile($this->company->id, $id);

    app()->call([$job, 'handle']);
    $first = [($this->row)($id), ($this->counts)()];
    app()->call([$job, 'handle']);

    expect($first[0]['mime'])->toBe('image/jpeg')
        ->and($first[1])->toBe([1, 1])
        ->and(($this->row)($id))->toBe($first[0])
        ->and(($this->read)($id))->toBe($jpeg)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('files')->where('id', $temporary)->exists()))->toBeFalse()
        ->and(($this->counts)())->toBe([1, 1]);
});

it('týž originál u dvou předmětů: obsah se smaže až po převodu obou; tentýž obrázek ve dvou formátech vede na týž JPEG', function () {
    Queue::fake([ConvertImageFile::class]);
    $other = People::create($this->company, 'Petr Novák', '+420602555222');
    $png = conversionEncoded(conversionImage(30, 20), 'png');
    $first = ($this->upload)($png);
    $second = app(Files::class)->storeIncoming(Actor::system($this->company->id), FileFixtures::stream($png), 'person', $other, 'communication');
    // Tentýž obrázek jako bezztrátové WebP: gd ho dekóduje na stejné pixely, převod dá tentýž JPEG.
    ob_start();
    imagewebp(conversionImage(30, 20), null, IMG_WEBP_LOSSLESS);
    $webp = ($this->upload)((string) ob_get_clean());
    ($this->process)();
    $shared = ($this->row)($first);

    app()->call([new ConvertImageFile($this->company->id, $first), 'handle']);
    $half = [($this->stored)($shared['storage_key']), FileFixtures::contents(app(Files::class)->read(Actor::system($this->company->id), $second, 'person', $other))];
    app()->call([new ConvertImageFile($this->company->id, $second), 'handle']);
    app()->call([new ConvertImageFile($this->company->id, $webp), 'handle']);

    expect($half)->toBe([true, $png])
        ->and(($this->stored)($shared['storage_key']))->toBeFalse()
        ->and(array_unique([($this->row)($first)['object_id'], ($this->row)($second)['object_id'], ($this->row)($webp)['object_id']]))->toHaveCount(1)
        ->and(($this->row)($webp)['mime'])->toBe('image/jpeg')
        ->and(($this->failures)())->toBe([])
        ->and(($this->counts)())->toBe([3, 1]);
});

it('velký JPEG se zmenší na 2560 px delší strany, PNG s průhledností dostane bílé pozadí', function () {
    $large = ($this->upload)(conversionEncoded(conversionImage(3000, 2000), 'jpeg'));
    $transparent = ($this->upload)(conversionEncoded(conversionImage(40, 30, transparent: true), 'png'));

    ($this->process)();

    $jpeg = ($this->read)($large);
    $flattened = imagecreatefromstring(($this->read)($transparent)) ?: throw new RuntimeException('JPEG nejde přečíst.');
    $pixel = imagecolorsforindex($flattened, (int) imagecolorat($flattened, 20, 15));
    expect(array_slice(getimagesizefromstring($jpeg) ?: [], 0, 3))->toBe([ImageConverter::MAX_SIDE, 1707, IMAGETYPE_JPEG])
        ->and([$pixel['red'] > 245, $pixel['green'] > 245, $pixel['blue'] > 245])->toBe([true, true, true]);
});

it('JPEG s orientací EXIF se otočí a zrcadlí podle ní', function (int $orientation, array $size, string $corners) {
    $id = ($this->upload)(conversionJpegWithOrientation($orientation));

    ($this->process)();

    $jpeg = ($this->read)($id);
    expect([array_slice(getimagesizefromstring($jpeg) ?: [], 0, 2), conversionCorners($jpeg)])->toBe([$size, $corners]);
})->with([
    // Uložený obrázek: vlevo nahoře červená, vpravo nahoře zelená, vlevo dole modrá, vpravo dole žlutá.
    'beze změny' => [1, [40, 20], 'rgby'],
    'zrcadlit vodorovně' => [2, [40, 20], 'gryb'],
    'otočit o 180°' => [3, [40, 20], 'ybgr'],
    'zrcadlit svisle' => [4, [40, 20], 'byrg'],
    'transponovat' => [5, [20, 40], 'rbgy'],
    'otočit doprava' => [6, [20, 40], 'bryg'],
    'transponovat přes vedlejší úhlopříčku' => [7, [20, 40], 'ygbr'],
    'otočit doleva' => [8, [20, 40], 'gyrb'],
]);

it('HEIC nad 50 Mpx podle hlavičky se odmítne bez dekódování; heif-dec běží s omezenou pamětí', function () {
    // Náhradní heif-dec před skutečným v PATH zapíše mez adresního prostoru, se kterou běží, a skončí chybou.
    $bin = sys_get_temp_dir().'/fake-heif-'.bin2hex(random_bytes(4));
    mkdir($bin);
    file_put_contents($bin.'/heif-dec', "#!/bin/sh\nulimit -v >> {$bin}/calls\nexit 1\n");
    chmod($bin.'/heif-dec', 0755);
    $path = (string) getenv('PATH');
    $setPath = function (string $value): void {
        putenv('PATH='.$value);
        $_SERVER['PATH'] = $_ENV['PATH'] = $value;
    };
    $setPath($bin.':'.$path);
    $this->beforeApplicationDestroyed(function () use ($setPath, $path, $bin) {
        $setPath($path);
        array_map('unlink', glob($bin.'/*') ?: []);
        rmdir($bin);
    });
    // Hlavička (box ispe) hlásí 10 000 × 10 000 px, obsah je malá fotka.
    $heic = (string) file_get_contents(base_path('tests/Fixtures/Files/photo.heic'));
    $huge = substr_replace($heic, pack('NN', 10_000, 10_000), (int) strpos($heic, 'ispe') + 8, 8);
    $hugeId = ($this->upload)($huge);
    $smallId = ($this->upload)($heic);

    ($this->process)();

    expect(file($bin.'/calls', FILE_IGNORE_NEW_LINES))->toBe([(string) (2 * 1024 * 1024)])
        ->and([($this->row)($hugeId)['converted_at'], ($this->row)($smallId)['mime']])->toBe([null, 'image/heic'])
        ->and(($this->failures)())->toEqualCanonicalizing([$hugeId, $smallId]);
});

it('poškozený obrázek: originál zůstane, jedna událost; opakovaný job ani pozdní selhání nic nepřidají', function () {
    $broken = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\0", 32);
    $id = ($this->upload)($broken);

    ($this->process)();
    $job = new ConvertImageFile($this->company->id, $id);
    app()->call([$job, 'handle']);
    $job->failed(new RuntimeException('výpadek'));

    expect(($this->row)($id))->toMatchArray(['converted_at' => null, 'mime' => 'image/heic'])
        ->and(($this->row)($id)['conversion_failed_at'])->not->toBeNull()
        ->and(($this->failures)())->toBe([$id])
        ->and(($this->read)($id))->toBe($broken)
        ->and(CompanyContext::run($this->company->id, fn () => StoredFiles::awaitsConversion($id)))->toBeFalse();
});

it('výpadek prostředí, pokusy došly: selhání a jedna událost; soubor čekající na kontrolu se mezitím nepřevádí', function () {
    Queue::fake([ConvertImageFile::class]);
    $id = ($this->upload)(conversionEncoded(conversionImage(10, 10), 'jpeg'));
    $job = new ConvertImageFile($this->company->id, $id);

    app()->call([$job, 'handle']);
    $pending = [($this->row)($id), CompanyContext::run($this->company->id, fn () => StoredFiles::awaitsConversion($id))];
    ($this->process)();
    $awaits = CompanyContext::run($this->company->id, fn () => StoredFiles::awaitsConversion($id));
    $job->failed(new RuntimeException('heif-dec chybí'));
    $job->failed(new RuntimeException('heif-dec chybí'));

    expect($pending[0])->toMatchArray(['converted_at' => null, 'conversion_failed_at' => null])
        ->and($pending[1])->toBeFalse()
        ->and(Queue::pushed(ConvertImageFile::class))->toHaveCount(1)
        ->and($awaits)->toBeTrue()
        ->and(($this->failures)())->toBe([$id])
        ->and(($this->row)($id)['converted_at'])->toBeNull()
        ->and(($this->read)($id))->toBe(conversionEncoded(conversionImage(10, 10), 'jpeg'));
});

it('PDF ani systémový soubor se nepřevádí; mez paměti PHP se po převodu vrátí', function () {
    // Mez těsně nad spotřebou procesu testů: převod ji zvedne (je-li pod 512 MB), nikdy nesníží, a pak vrátí.
    $original = (string) ini_get('memory_limit');
    $limit = (string) (memory_get_usage(true) + 64 * 1024 * 1024);
    ini_set('memory_limit', $limit);
    $this->beforeApplicationDestroyed(fn () => ini_set('memory_limit', $original));
    $pdf = ($this->upload)('%PDF-1.7 doklad');
    $system = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream(conversionEncoded(conversionImage(10, 10), 'jpeg')), 'person', $this->person, 'communication');
    $photo = ($this->upload)(conversionEncoded(conversionImage(10, 10), 'jpeg'));

    ($this->process)();
    app()->call([new ConvertImageFile($this->company->id, $system), 'handle']);

    expect(($this->row)($pdf))->toMatchArray(['converted_at' => null, 'conversion_failed_at' => null])
        ->and(($this->row)($system))->toMatchArray(['converted_at' => null, 'conversion_failed_at' => null])
        ->and(($this->row)($photo)['converted_at'])->toBeString()
        ->and(CompanyContext::run($this->company->id, fn () => [StoredFiles::awaitsConversion($pdf), StoredFiles::awaitsConversion($system)]))->toBe([false, false])
        ->and(ini_get('memory_limit'))->toBe($limit)
        ->and(($this->failures)())->toBe([]);
});

it('obsah souboru a otisk originálu jdou vyměnit jen jednou, spolu se zápisem převodu; jinak identita zůstává neměnná', function () {
    Queue::fake([ConvertImageFile::class]);
    $id = ($this->upload)(conversionEncoded(conversionImage(10, 10), 'png'));
    $original = ($this->row)($id)['object_id'];
    $target = ($this->row)(($this->upload)(conversionEncoded(conversionImage(12, 12), 'png')))['object_id'];
    $update = fn (array $values) => app(Actions::class)->run(Actor::system($this->company->id), new class($id, $values) implements Action, Free
    {
        /** @param  array<string, mixed>  $values */
        public function __construct(public string $fileId, public array $values) {}

        public function handle(ActionContext $context): array
        {
            DB::table('files')->where('id', $this->fileId)->update($this->values);

            return [];
        }
    });

    expect(fn () => $update(['object_id' => $target]))->toThrow(QueryException::class, 'Identitu souboru nelze měnit')
        ->and(fn () => $update(['original_sha256' => str_repeat('a', 64)]))->toThrow(QueryException::class, 'Identitu souboru nelze měnit')
        ->and(fn () => $update(['object_id' => $target, 'converted_at' => now()]))->toThrow(QueryException::class, 'files_original_check');
    $update(['object_id' => $target, 'converted_at' => now(), 'original_sha256' => str_repeat('a', 64)]);
    expect(($this->row)($id)['object_id'])->toBe($target)
        ->and(fn () => $update(['object_id' => $original, 'converted_at' => now()->addMinute()]))->toThrow(QueryException::class, 'Identitu souboru nelze měnit')
        ->and(fn () => $update(['converted_at' => null]))->toThrow(QueryException::class, 'Identitu souboru nelze měnit')
        ->and(fn () => $update(['original_sha256' => str_repeat('b', 64)]))->toThrow(QueryException::class, 'Identitu souboru nelze měnit');
});
