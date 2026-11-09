<?php

use App\Domain\Ai\Reply;

/*
 * Textové pole z odpovědi podle schématu: věta o změnách i shrnutí rozhovoru berou jen použitelný
 * text, cokoli jiného je `null` a platí záloha volajícího.
 */

it('vrátí pole bez okrajových mezer', function () {
    expect(Reply::withText('{"summary": "  Řešili jste dlažbu.  "}')->outputText('summary', 100))->toBe('Řešili jste dlažbu.');
});

it('nepoužitelnou odpověď nevrátí', function (string $text) {
    expect(Reply::withText($text)->outputText('summary', 5))->toBeNull();
})->with([
    'text místo JSON' => 'Řešili jste dlažbu.',
    'uříznutý JSON' => '{"summary": "Ře',
    'chybí pole' => '{"sentence": "Ahoj"}',
    'pole není text' => '{"summary": 5}',
    'prázdné' => '{"summary": "   "}',
    'delší než strop' => '{"summary": "šestka"}',
]);

it('strop počítá znaky, ne bajty', function () {
    expect(Reply::withText('{"summary": "žžžžž"}')->outputText('summary', 5))->toBe('žžžžž');
});
