<?php

use App\Domain\Exports\Archive\ArchiveStore;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\Files\FileFixtures;

/*
 * Dočasný archiv exportu na disku (#71): bezpečná jména, soukromá práva a úklid podle konce platnosti.
 */

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/export-archive-'.Str::uuid7();
    config(['files.root' => $this->root]);
    $this->store = new ArchiveStore;
    $this->company = (string) Str::uuid7();
    $this->export = (string) Str::uuid7();
});

afterEach(fn () => File::deleteDirectory($this->root));

it('jméno vedoucí ven z archivu, vyhrazené nebo podruhé odmítne', function (string $name) {
    $archive = $this->store->begin($this->company, $this->export);
    $archive->addText('documents/1.isdoc', 'obsah');

    expect(fn () => $archive->addText($name, 'x'))->toThrow(LogicException::class)
        ->and(fn () => $archive->addStream($name, FileFixtures::stream('x')))->toThrow(LogicException::class);
})->with(['../ven.txt', 'a/../../ven.txt', '/etc/passwd', 'a//b', './a', '', 'a\\b', 'C:/a', "a\0b", 'documents/1.isdoc', 'Documents/1.ISDOC', 'missing.txt', 'Empty.txt']);

it('jméno, které se liší jen složením diakritiky, je totéž jméno', function () {
    $archive = $this->store->begin($this->company, $this->export);
    $archive->addText('files/Střecha.txt', 'x');

    expect(fn () => $archive->addText((string) Normalizer::normalize('files/Střecha.txt', Normalizer::FORM_D), 'x'))->toThrow(LogicException::class, 'podruhé');
});

it('výčet chybějícího má jméno, které dal druh exportu, a část ho použít nesmí', function () {
    $archive = $this->store->begin($this->company, $this->export, 'co-chybi.txt');
    expect(fn () => $archive->addText('Co-chybi.txt', 'x'))->toThrow(LogicException::class);
    $archive->missing('a.pdf', 'Chybí.');
    $this->store->publish($this->company, $this->export, $archive, now()->addDay());

    $zip = new ZipArchive;
    $zip->open((string) $this->store->find($this->company, $this->export));
    expect($zip->numFiles)->toBe(1)->and($zip->getFromName('co-chybi.txt'))->toContain('a.pdf: Chybí.');
});

it('hotový archiv čte jen vlastník procesu, má obsah textu i streamu a po dokončení nezbude pracovní adresář', function () {
    $archive = $this->store->begin($this->company, $this->export);
    $archive->addText('people.json', '{"jméno":"Král"}');
    $archive->addStream('files/Střecha.png', FileFixtures::stream(FileFixtures::png()));
    expect($this->store->find($this->company, $this->export))->toBeNull();

    $this->store->publish($this->company, $this->export, $archive, now()->addDay());

    $path = (string) $this->store->find($this->company, $this->export);
    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::CHECKCONS))->toBeTrue()
        ->and($zip->getFromName('people.json'))->toBe('{"jméno":"Král"}')->and($zip->getFromName('files/Střecha.png'))->toBe(FileFixtures::png())
        ->and(fileperms($path) & 0777)->toBe(0600)->and(fileperms(dirname($path)) & 0777)->toBe(0700)
        ->and(File::directories(dirname($path)))->toBe([]);
});

it('text po kusech jde na disk průběžně, v archivu je celý a komprimovaný; když výroba kusů selže, soubor v něm není', function () {
    $archive = $this->store->begin($this->company, $this->export);
    $onDisk = [];
    $chunks = function () use (&$onDisk): Generator {
        foreach ([1, 2, 3] as $_) {
            clearstatcache();
            $onDisk[] = filesize("{$this->root}/exports/{$this->company}/{$this->export}.build/1.part");
            yield str_repeat('a', 1000);
        }
    };
    $archive->addText('messages.json', $chunks());
    $broken = function (): Generator {
        yield 'začátek';
        throw new RuntimeException('Databáze spadla.');
    };
    expect(fn () => $archive->addText('rooms.json', $broken()))->toThrow(RuntimeException::class, 'Databáze spadla.');
    $this->store->publish($this->company, $this->export, $archive, now()->addDay());

    $zip = new ZipArchive;
    $zip->open((string) $this->store->find($this->company, $this->export));
    expect($onDisk)->toBe([0, 1000, 2000])->and($zip->numFiles)->toBe(1)
        ->and($zip->getFromName('messages.json'))->toBe(str_repeat('a', 3000))
        ->and($zip->statName('messages.json')['comp_size'])->toBeLessThan(1000);
});

it('nový pokus začíná od prázdného archivu', function () {
    $this->store->begin($this->company, $this->export)->addText('stary.txt', 'x');

    $archive = $this->store->begin($this->company, $this->export);
    $archive->addText('novy.txt', 'y');
    $this->store->publish($this->company, $this->export, $archive, now()->addDay());

    $zip = new ZipArchive;
    $zip->open((string) $this->store->find($this->company, $this->export));
    expect($zip->numFiles)->toBe(1)->and($zip->getNameIndex(0))->toBe('novy.txt');
});

it('úklid smaže archiv po konci platnosti a den starý zbytek úlohy, platný archiv a běžící úlohu nechá', function () {
    [$valid, $running, $dead] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
    foreach ([[$this->export, now()], [$valid, now()->addMinute()]] as [$id, $expiresAt]) {
        $this->store->publish($this->company, $id, $this->store->begin($this->company, $id), $expiresAt);
    }
    $this->store->begin($this->company, $running)->addText('a.txt', 'x');
    $this->store->begin($this->company, $dead)->addText('a.txt', 'x');
    $directory = "{$this->root}/exports/{$this->company}";
    touch("{$directory}/{$dead}.build/1.part", now()->subDays(2)->getTimestamp());

    expect($this->store->clean(now()))->toBe(2)
        ->and($this->store->find($this->company, $this->export))->toBeNull()
        ->and($this->store->find($this->company, $valid))->not->toBeNull()
        ->and(is_file("{$directory}/{$running}.build/1.part"))->toBeTrue()
        ->and(is_file("{$directory}/{$dead}.build/1.part"))->toBeFalse();
});

it('archiv, který úklid smazat nedokázal, zapíše do logu jako chybu', function () {
    $this->store->publish($this->company, $this->export, $this->store->begin($this->company, $this->export), now());
    $path = "{$this->root}/exports/{$this->company}/{$this->export}.zip";
    Log::spy();
    File::partialMock()->shouldReceive('delete')->once()->with($path)->andReturnFalse();
    try {
        expect($this->store->clean(now()))->toBe(0);
    } finally {
        File::swap(new Filesystem);
    }

    expect(is_file($path))->toBeTrue();
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $context['path'] === $path);
});

it('cesta archivu vzniká jen z ID', function () {
    $this->store->find('../../etc', $this->export);
})->throws(LogicException::class);
