<?php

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
