<?php

use App\Domain\Files\Content\AudioContent;
use App\Domain\Files\Content\ContentPolicy;
use App\Domain\Files\FileRejected;
use Tests\Support\Files\FileFixtures;

it('typ určí z obsahu a výsledek ponechá ve streamu', function () {
    $content = (new ContentPolicy)->prepare(FileFixtures::stream(FileFixtures::png()));
    try {
        expect($content->mime)->toBe('image/png')
            ->and($content->sha256)->toBe(hash('sha256', FileFixtures::png()))
            ->and(stream_get_contents($content->stream))->toBe(FileFixtures::png());
    } finally {
        fclose($content->stream);
    }
});

it('pustí ISDOC podle XML a odmítne běžné XML i ZIP', function () {
    $xml = '<?xml version="1.0"?><Invoice xmlns="http://isdoc.cz/namespace/2013" version="6.0.2"/>';
    $valid = (new ContentPolicy)->prepare(FileFixtures::stream($xml));
    expect($valid->mime)->toBe('application/vnd.isdoc+xml');
    fclose($valid->stream);
    $withoutDeclaration = (new ContentPolicy)->prepare(FileFixtures::stream('<Invoice xmlns="http://isdoc.cz/namespace/2013"/>'));
    expect($withoutDeclaration->mime)->toBe('application/vnd.isdoc+xml');
    fclose($withoutDeclaration->stream);
    expect(fn () => (new ContentPolicy)->prepare(FileFixtures::stream('<?xml version="1.0"?><Invoice xmlns="http://isdoc.cz/namespace/2013">')))->toThrow(FileRejected::class)
        ->and(fn () => (new ContentPolicy)->prepare(FileFixtures::stream('<?xml version="1.0"?><!DOCTYPE Invoice><Invoice xmlns="http://isdoc.cz/namespace/2013"/>')))->toThrow(FileRejected::class);
    expect(fn () => (new ContentPolicy)->prepare(FileFixtures::stream('<?xml version="1.0"?><root/>')))->toThrow(FileRejected::class)
        ->and(fn () => (new ContentPolicy)->prepare(FileFixtures::stream("PK\x03\x04".str_repeat("\0", 40))))->toThrow(FileRejected::class);
});

it('odmítne fotku větší než 20 MB bez načtení celé do paměti', function () {
    $stream = FileFixtures::stream(FileFixtures::png());
    fseek($stream, 20_000_000);
    fwrite($stream, 'x');
    rewind($stream);
    try {
        expect(fn () => (new ContentPolicy)->prepare($stream))->toThrow(FileRejected::class, 'povolenou velikost');
    } finally {
        fclose($stream);
    }
});

it('rozliší Opus od jiných OGG kodeků', function () {
    $header = "OggS\x00\x02".str_repeat("\0", 20)."\x01\x13";
    $opus = $header.'OpusHead'.str_repeat("\0", 11);
    $vorbis = $header."\x01vorbis".str_repeat("\0", 12);
    $content = (new ContentPolicy)->prepare(FileFixtures::stream($opus));
    expect($content->mime)->toBeIn(['audio/ogg', 'application/ogg']);
    fclose($content->stream);
    $stream = FileFixtures::stream($vorbis);
    try {
        expect(fn () => AudioContent::validate($stream, 'audio/ogg'))->toThrow(FileRejected::class);
    } finally {
        fclose($stream);
    }
});

it('povolí AAC ADTS a MP3 s dlouhým ID3 tagem', function () {
    $aac = "\xff\xf1\x50\x80\x02\x9f\xfc".str_repeat("\x00", 100);
    $mp3 = "ID3\x04\x00\x00\x00\x00\x46\x28".str_repeat("\x00", 9000)."\xff\xfb\x90\x64".str_repeat("\x00", 500);
    foreach ([$aac, $mp3] as $sample) {
        $result = (new ContentPolicy)->prepare(FileFixtures::stream($sample));
        expect($result->mime)->toBeIn(['audio/x-hx-aac-adts', 'audio/aac', 'audio/mpeg']);
        fclose($result->stream);
    }
});
