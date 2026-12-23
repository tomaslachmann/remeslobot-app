<?php

use App\Domain\Files\Content\ContentPolicy;
use App\Domain\Files\FileRejected;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\OfficeFixtures;
use Tests\TestCase;

uses(TestCase::class);

const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

/** Přijatý typ, nebo kód odmítnutí. */
function officeOutcome(string $bytes, ?string $mediaType = null): string
{
    try {
        $content = app(ContentPolicy::class)->prepare(FileFixtures::stream($bytes), $mediaType);
    } catch (FileRejected $rejected) {
        return $rejected->reasonCode;
    }
    expect(FileFixtures::contents($content->stream))->toBe($bytes);

    return $content->mime;
}

it('Word a Excel pozná z obsahu a nechá je beze změny', function (string $bytes, string $mime) {
    expect(officeOutcome($bytes))->toBe($mime);
})->with([
    'Word' => [fn () => OfficeFixtures::docx(), DOCX_MIME],
    'Excel' => [fn () => OfficeFixtures::xlsx(), XLSX_MIME],
    'hlavní část až za 8 kB jiných částí' => [fn () => OfficeFixtures::zip([
        'docProps/thumbnail.jpeg' => random_bytes(20_000),
        'word/document.xml' => '<w:document/>',
        '[Content_Types].xml' => OfficeFixtures::contentTypes(['/word/document.xml' => OfficeFixtures::DOCX_MAIN]),
    ]), DOCX_MIME],
    'Word s vloženým sešitem zůstane Word' => [fn () => OfficeFixtures::docx(['word/embeddings/sheet.xlsx' => OfficeFixtures::xlsx()]), DOCX_MIME],
]);

it('makra odmítne s důvodem, i když se soubor tváří jako běžný', function (string $bytes) {
    expect(officeOutcome($bytes))->toBe(FileRejected::HAS_MACROS);
})->with([
    'docm' => [fn () => OfficeFixtures::docx(mainType: OfficeFixtures::DOCM_MAIN)],
    'xlsm' => [fn () => OfficeFixtures::xlsx(mainType: OfficeFixtures::XLSM_MAIN)],
    'vbaProject.bin v běžném Wordu' => [fn () => OfficeFixtures::docx(['word/VbaProject.bin' => 'x'])],
    'přejmenovaný projekt maker' => [fn () => OfficeFixtures::xlsx(['[Content_Types].xml' => OfficeFixtures::contentTypes([
        '/xl/workbook.xml' => OfficeFixtures::XLSX_MAIN, '/xl/data.bin' => 'application/vnd.ms-office.vbaProject',
    ])])],
    'stará makra Excelu' => [fn () => OfficeFixtures::xlsx(['[Content_Types].xml' => OfficeFixtures::contentTypes([
        '/xl/workbook.xml' => OfficeFixtures::XLSX_MAIN, '/xl/macrosheets/sheet1.xml' => 'application/vnd.ms-excel.macrosheet+xml',
    ])])],
]);

it('starý formát i soubor zamčený heslem odmítne s důvodem', function () {
    expect(officeOutcome("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 600)))->toBe(FileRejected::LEGACY_FORMAT);
});

it('balík se zašifrovanou částí odmítne jako soubor pod heslem', function () {
    $locked = OfficeFixtures::encrypted(OfficeFixtures::docx(['word/media/photo.jpeg' => 'x']), 'word/media/photo.jpeg');

    expect(officeOutcome($locked))->toBe(FileRejected::LEGACY_FORMAT);
});

it('jiný ZIP, poškozený balík a balík nad limity odmítne', function (string $bytes) {
    expect(officeOutcome($bytes))->toBe(FileRejected::INVALID_CONTENT);
})->with([
    'archiv se soubory' => [fn () => OfficeFixtures::zip(['nabidka.pdf' => '%PDF-1.7'])],
    'jiný dokument Office' => [fn () => OfficeFixtures::docx(mainType: 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml')],
    'uříznutý Word' => [fn () => substr(OfficeFixtures::docx(), 0, -40)],
    'DTD ve výčtu typů' => [fn () => OfficeFixtures::docx(['[Content_Types].xml' => OfficeFixtures::contentTypes(['/word/document.xml' => OfficeFixtures::DOCX_MAIN], '<!DOCTYPE Types>')])],
    'výčet typů nad 1 MB' => [fn () => OfficeFixtures::docx(['[Content_Types].xml' => OfficeFixtures::contentTypes(['/word/document.xml' => OfficeFixtures::DOCX_MAIN]).str_repeat(' ', 1_000_000)])],
    'druhý výčet typů jinou velikostí písmen' => [fn () => OfficeFixtures::docx(['[content_types].xml' => OfficeFixtures::contentTypes(['/word/document.xml' => OfficeFixtures::DOCM_MAIN])])],
    // ZipArchive stejné jméno přepíše, druhé se proto přejmenuje až v hotovém archivu.
    'dva výčty typů stejného jména' => [fn () => str_replace('[Content_Types].xmX', '[Content_Types].xml', OfficeFixtures::docx([
        '[Content_Types].xmX' => OfficeFixtures::contentTypes(['/word/document.xml' => OfficeFixtures::DOCM_MAIN]),
    ]))],
    'zip-bomba' => [fn () => OfficeFixtures::docx(['word/bomb.xml' => str_repeat('0', 5_000_000)])],
    'příliš mnoho částí' => [fn () => OfficeFixtures::docx(array_fill_keys(array_map(fn (int $i): string => "word/p{$i}", range(1, 10_000)), 'x'))],
]);

it('Word pustí do 20 MB, Excel do 10 MB', function () {
    $elevenMegabytes = random_bytes(11_000_000);
    expect(officeOutcome(OfficeFixtures::docx(['word/media/photo.jpeg' => $elevenMegabytes])))->toBe(DOCX_MIME)
        ->and(officeOutcome(OfficeFixtures::xlsx(['xl/media/photo.jpeg' => $elevenMegabytes])))->toBe(FileRejected::TOO_LARGE)
        ->and(officeOutcome(OfficeFixtures::docx(['word/media/photo.jpeg' => $elevenMegabytes.$elevenMegabytes])))->toBe(FileRejected::TOO_LARGE);
});

it('kde se berou jen obrázky, Word neprojde', function () {
    expect(officeOutcome(OfficeFixtures::docx(), 'image'))->toBe(FileRejected::TYPE_NOT_ACCEPTED);
});
