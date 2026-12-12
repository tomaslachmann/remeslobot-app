<?php

use App\Domain\Actions\Actor;
use App\Domain\Files\Conversion\ImageConverter;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ConvertImageFile;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\StoredFiles;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\People;

/*
 * Převod nahraných obrázků na jeden formát pro PDF (#1961): po čisté kontrole virů vznikne vedle originálu JPEG
 * s delší stranou nejvýš 2560 px. Kontrola virů je fake, fronta synchronní (phpunit.xml), dekodéry skutečné
 * (gd a `heif-dec` v obrazu API i v CI).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | HEIC z iPhonu prošel kontrolou | JPEG téhož předmětu a třídy uchování jako systémový soubor; originál beze změny |
 * | velký JPEG | zmenšený na 2560 px delší strany |
 * | JPEG s orientací EXIF 1–8 | výsledek otočený a zrcadlený podle orientace (barevné rohy na svém místě) |
 * | HEIC, jehož hlavička hlásí víc než 50 Mpx | odmítne se před dekódováním (`heif-dec` se nespustí), selhání |
 * | `heif-dec` | běží s omezeným adresním prostorem (`prlimit`, 2 GiB) |
 * | PNG s průhledností | JPEG s bílým pozadím |
 * | poškozený obrázek | originál zůstane, žádný JPEG, jedna událost `file.conversion_failed`; opakovaný job nic nepřidá |
 * | výpadek prostředí, pokusy došly | totéž: selhání a jedna událost |
 * | soubor čeká na kontrolu virů | nepřevádí se a na převod nečeká |
 * | PDF, systémový soubor | nepřevádí se |
 * | paměť | mez PHP se po převodu vrátí |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    app()->instance(ObjectStore::class, new MemoryObjectStore);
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
        ->first(['files.converted_file_id', 'files.conversion_failed_at', 'files.subject_type', 'files.subject_id', 'files.retention_class', 'files.origin', 'file_objects.mime', 'file_objects.sha256']));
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

it('HEIC z iPhonu po čisté kontrole: JPEG vedle originálu jako systémový soubor téhož předmětu a třídy uchování', function () {
    $heic = (string) file_get_contents(base_path('tests/Fixtures/Files/photo.heic'));
    $id = ($this->upload)($heic);
    $before = ($this->row)($id);

    ($this->process)();

    $original = ($this->row)($id);
    $converted = ($this->row)((string) $original['converted_file_id']);
    $jpeg = ($this->read)((string) $original['converted_file_id']);
    expect($original)->toMatchArray(['mime' => 'image/heic', 'sha256' => $before['sha256'], 'conversion_failed_at' => null])
        ->and(CompanyContext::run($this->company->id, fn () => StoredFiles::convertedOf($id)))->toBe($original['converted_file_id'])
        ->and($converted)->toMatchArray([
            'mime' => 'image/jpeg', 'origin' => 'system', 'subject_type' => 'person', 'subject_id' => $this->person,
            'retention_class' => 'communication', 'converted_file_id' => null, 'conversion_failed_at' => null,
        ])
        ->and(array_slice(getimagesizefromstring($jpeg) ?: [], 0, 2))->toBe([80, 60])
        ->and(($this->read)($id))->toBe($heic)
        ->and(($this->failures)())->toBe([]);
});

it('velký JPEG se zmenší na 2560 px delší strany, PNG s průhledností dostane bílé pozadí', function () {
    $large = ($this->upload)(conversionEncoded(conversionImage(3000, 2000), 'jpeg'));
    $transparent = ($this->upload)(conversionEncoded(conversionImage(40, 30, transparent: true), 'png'));

    ($this->process)();

    $jpeg = ($this->read)((string) ($this->row)($large)['converted_file_id']);
    $flattened = imagecreatefromstring(($this->read)((string) ($this->row)($transparent)['converted_file_id'])) ?: throw new RuntimeException('JPEG nejde přečíst.');
    $pixel = imagecolorsforindex($flattened, (int) imagecolorat($flattened, 20, 15));
    expect(array_slice(getimagesizefromstring($jpeg) ?: [], 0, 3))->toBe([ImageConverter::MAX_SIDE, 1707, IMAGETYPE_JPEG])
        ->and([$pixel['red'] > 245, $pixel['green'] > 245, $pixel['blue'] > 245])->toBe([true, true, true]);
});

it('JPEG s orientací EXIF se otočí a zrcadlí podle ní', function (int $orientation, array $size, string $corners) {
    $id = ($this->upload)(conversionJpegWithOrientation($orientation));

    ($this->process)();

    $jpeg = ($this->read)((string) ($this->row)($id)['converted_file_id']);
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
        ->and([($this->row)($hugeId)['converted_file_id'], ($this->row)($smallId)['converted_file_id']])->toBe([null, null])
        ->and(($this->failures)())->toEqualCanonicalizing([$hugeId, $smallId]);
});

it('poškozený obrázek: originál zůstane, JPEG nevznikne, jedna událost; opakovaný job ani pozdní selhání nic nepřidají', function () {
    $broken = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\0", 32);
    $id = ($this->upload)($broken);

    ($this->process)();
    $job = new ConvertImageFile($this->company->id, $id);
    app()->call([$job, 'handle']);
    $job->failed(new RuntimeException('výpadek'));

    expect(($this->row)($id))->toMatchArray(['converted_file_id' => null, 'mime' => 'image/heic'])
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

    expect($pending[0])->toMatchArray(['converted_file_id' => null, 'conversion_failed_at' => null])
        ->and($pending[1])->toBeFalse()
        ->and(Queue::pushed(ConvertImageFile::class))->toHaveCount(1)
        ->and($awaits)->toBeTrue()
        ->and(($this->failures)())->toBe([$id])
        ->and(($this->row)($id)['converted_file_id'])->toBeNull();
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

    expect(($this->row)($pdf))->toMatchArray(['converted_file_id' => null, 'conversion_failed_at' => null])
        ->and(($this->row)($system))->toMatchArray(['converted_file_id' => null, 'conversion_failed_at' => null])
        ->and(($this->row)($photo)['converted_file_id'])->toBeString()
        ->and(CompanyContext::run($this->company->id, fn () => [StoredFiles::awaitsConversion($pdf), StoredFiles::awaitsConversion($system)]))->toBe([false, false])
        ->and(ini_get('memory_limit'))->toBe($limit)
        ->and(($this->failures)())->toBe([]);
});
