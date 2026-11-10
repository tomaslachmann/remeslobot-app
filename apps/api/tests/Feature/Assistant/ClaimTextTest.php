<?php

use App\Domain\Assistant\Tools\Placeholders\ClaimText;

/*
 * Kontrakt zástupných míst (návrh §2.2, rozhodnutí manažera k #623): každé `{claim:n}` má tvrzení
 * s frází a každé tvrzení s frází je použité. Tvrzení bez fráze je jen opora pro kontrolu.
 */

it('text bez míst a bez tvrzení je v pořádku a nemění se', function () {
    $text = new ClaimText('Kde se bude pracovat?', []);

    expect($text->violation())->toBeNull()
        ->and($text->rendered())->toBe('Kde se bude pracovat?');
});

it('tvrzení bez fráze v textu být nemusí', function () {
    expect((new ClaimText('Jsme instalatéři.', [null]))->violation())->toBeNull();
});

it('kód doplní jen frázi, i opakovaně a v pořadí podle čísla', function () {
    $text = new ClaimText('Je to {claim:2}, tedy {claim:1}, zase {claim:2}.', ['ve čtvrtek', 'od 350 Kč']);

    expect($text->violation())->toBeNull()
        ->and($text->rendered())->toBe('Je to od 350 Kč, tedy ve čtvrtek, zase od 350 Kč.');
});

it('fráze, která sama vypadá jako místo, se znovu nedosazuje', function () {
    expect((new ClaimText('{claim:1} a {claim:2}', ['{claim:2}', 'x']))->rendered())->toBe('{claim:2} a x');
});

// Cena za balení končí tečkou („/bal.“) stejně jako datum záznamu („14. 9.“).
it('fráze končící tečkou nenese před tečkou věty tu svou, jinde ji má celou', function () {
    $text = new ClaimText('Je to {claim:1}. Tedy {claim:1}, ano.', ['od 350 Kč/bal.']);

    expect($text->violation())->toBeNull()
        ->and($text->rendered())->toBe('Je to od 350 Kč/bal. Tedy od 350 Kč/bal., ano.');
});

it('slovo klíče bez závorky ani jiná složená závorka místo není: text projde a nemění se', function () {
    $text = new ClaimText('Reklamace (claim) má číslo {A12}.', []);

    expect($text->violation())->toBeNull()
        ->and($text->rendered())->toBe('Reklamace (claim) má číslo {A12}.');
});

it('porušení kontraktu řekne modelu, co opravit', function (string $text, array $phrases, string $expected) {
    expect((new ClaimText($text, $phrases))->violation())->toContain($expected);
})->with([
    'prázdný text' => ['  ', [], 'prázdný'],
    'místo bez tvrzení' => ['Cena {claim:2}.', ['x'], 'Místo {claim:2} nemá tvrzení'],
    'místo u tvrzení bez fráze' => ['Jsme {claim:1}.', [null], 'Tvrzení 1 se do textu nedoplňuje'],
    'nepoužitá fráze' => ['Dobrý den.', ['x'], 'Tvrzení 1 není v textu použité'],
    'nula' => ['Cena {claim:0}.', ['x'], 'Zástupné místo má tvar'],
    'bez čísla' => ['Cena {claim}.', ['x'], 'Zástupné místo má tvar'],
    'useknuté' => ['Cena {claim:1', ['x'], 'Zástupné místo má tvar'],
    'místo vložené do useknutého místa' => ['Cena {cl{claim:1}aim:1}.', ['x'], 'Zástupné místo má tvar'],
]);
