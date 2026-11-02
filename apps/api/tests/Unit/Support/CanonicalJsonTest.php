<?php

use App\Support\Json\CanonicalJson;
use Tests\Support\Contracts;

/*
 * Kanonický JSON (RFC 8785) dává stejné bajty jako telefon: sdílené vektory
 * v `packages/contracts/signatures/jcs.json`.
 */

/**
 * @return array<string, array{mixed, string, string}>
 */
function jcsVectors(): array
{
    /** @var array{vectors: list<array{name: string, input: mixed, canonical: string, sha256: string}>} $file */
    $file = json_decode(Contracts::read('signatures/jcs.json'), true, flags: JSON_THROW_ON_ERROR);

    return array_column(array_map(fn (array $vector) => [$vector['name'], [$vector['input'], $vector['canonical'], $vector['sha256']]], $file['vectors']), 1, 0);
}

it('vstup dá přesně kanonické bajty a jejich otisk', function (mixed $input, string $canonical, string $sha256) {
    expect(CanonicalJson::encode($input))->toBe($canonical)
        ->and(hash('sha256', CanonicalJson::encode($input)))->toBe($sha256);
})->with(jcsVectors());

it('celé číslo mimo přesnost double zapíše jako telefon, NaN ani nekonečno nezná', function () {
    expect(CanonicalJson::encode(PHP_INT_MAX))->toBe('9223372036854776000')
        ->and(fn () => CanonicalJson::encode(NAN))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CanonicalJson::encode(INF))->toThrow(InvalidArgumentException::class);
});
