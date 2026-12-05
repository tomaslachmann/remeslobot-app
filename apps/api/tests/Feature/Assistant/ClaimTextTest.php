<?php

use App\Domain\Assistant\Tools\Placeholders\ClaimText;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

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

/*
 * Čas ve frázi a ještě jednou v textu (živé zkoušení 4. 12. 2026, `reply_customer` na Sonnetu): fráze jsou postavené
 * stejně jako u tvrzení `free_window` (víc časů téhož dne) a `appointment` (začátek termínu).
 */
function claimTextFreeWindow(): string
{
    return SpokenTime::onSameDay([CarbonImmutable::parse('2026-12-08 08:00', 'Europe/Prague'), CarbonImmutable::parse('2026-12-08 10:00', 'Europe/Prague')], Timezone::fromName('Europe/Prague'));
}

function claimTextAppointment(): string
{
    return SpokenTime::on(CarbonImmutable::parse('2026-12-11 09:00', 'Europe/Prague'), Timezone::fromName('Europe/Prague'));
}

function claimTextFridayAtTen(): string
{
    return SpokenTime::on(CarbonImmutable::parse('2026-12-11 10:00', 'Europe/Prague'), Timezone::fromName('Europe/Prague'));
}

it('den v týdnu, den s měsícem nebo hodina bez jiného dne z fráze času znovu v textu se odmítnou a model dostane frázi', function (string $text, Closure $phrase) {
    $violation = (new ClaimText($text, [$phrase()]))->violation();

    expect($violation)->toContain('Den, datum ani hodinu do textu nepiš', '{claim:1}', '„'.$phrase().'“');
})->with([
    'volné okno: den v týdnu podruhé' => ['Pondělí dopoledne bohužel volné není. V úterý by to šlo {claim:1}.', fn () => claimTextFreeWindow()],
    'volné okno: týž den v jiné větě' => ['V úterý v 9 už nic není, šlo by to {claim:1}.', fn () => claimTextFreeWindow()],
    'termín: den s měsícem podruhé' => ['Zaměření je 11. prosince {claim:1}.', fn () => claimTextAppointment()],
    'termín: den v týdnu podruhé' => ['V pátek je zaměření domluvené {claim:1}.', fn () => claimTextAppointment()],
    'termín: den v týdnu až za místem' => ['Zaměření je {claim:1}, v pátek se ozvu.', fn () => claimTextAppointment()],
    'volné okno: den bez předložky před místem' => ['Přesuneme to na úterý {claim:1}.', fn () => claimTextFreeWindow()],
    'volné okno: den bez předložky v jiné větě' => ['Úterý dopoledne by šlo. Hodí se vám {claim:1}?', fn () => claimTextFreeWindow()],
    'volné okno: samotná hodina podruhé (#1781)' => ['Šlo by to {claim:1}, tedy v 10:00.', fn () => claimTextFreeWindow()],
]);

it('jiný den (i se stejnou hodinou) nebo jiné datum mimo místo projdou, stejně jako dvě tvrzení času a fráze bez času', function (string $text, array $phrases) {
    expect((new ClaimText($text, $phrases))->violation())->toBeNull();
})->with([
    'jiný den v týdnu' => ['Pondělí dopoledne už je plné. {claim:1}', [claimTextFreeWindow()]],
    'jiný den, stejná hodina' => ['Ve čtvrtek v 10:00 ne, šlo by to {claim:1}.', [claimTextFridayAtTen()]],
    'jiný den, stejná hodina, čárka' => ['Ve čtvrtek v 10:00 už je obsazeno, šlo by to {claim:1}.', [claimTextFridayAtTen()]],
    'jiný den téhož měsíce' => ['Pondělí 7. prosince nejde, šlo by to {claim:1}.', [claimTextFreeWindow()]],
    'den, který obsahuje den z fráze' => ['Do 18. prosince dám vědět, zatím {claim:1}.', [claimTextFreeWindow()]],
    'jiný tvar dne' => ['Platí to do pátku, zaměření je {claim:1}.', [claimTextAppointment()]],
    'cizí předložka před místem kód neřeší' => ['Zaměření je domluvené na {claim:1}.', [claimTextAppointment()]],
    'dvě tvrzení času' => ['Zaměření je {claim:2}, další volno {claim:1}.', [claimTextFreeWindow(), claimTextAppointment()]],
    'částka' => ['Stojí to {claim:1}, platí to do pátku.', ['od 350 Kč']],
]);
