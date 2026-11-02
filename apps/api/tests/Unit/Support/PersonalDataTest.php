<?php

use Illuminate\Support\Str;
use Tests\Support\PersonalData;

/**
 * Osobní údaje, které testy hledají: telefon, jméno a e-mail.
 *
 * @return list<string>
 */
function personalValues(): array
{
    return ['+420 731 000 111', 'Jan Novák', 'jan.novak@example.cz'];
}

it('najde telefon v každém zápisu: s předvolbou i bez, s oddělovači i bez', function (mixed $payload) {
    expect(PersonalData::found($payload, personalValues()))->toBe(['+420731000111']);
})->with([
    'E.164' => ['+420731000111'],
    'mezinárodní s mezerami' => ['+420 731 000 111'],
    'předvolba bez plusu' => ['420731000111'],
    'předvolba 00' => ['00420731000111'],
    'předvolba 00 s mezerami' => ['00420 731 000 111'],
    'předvolba v závorce' => ['(+420) 731 000 111'],
    'národní' => ['731000111'],
    'národní s mezerami' => ['731 000 111'],
    'pomlčky' => ['731-000-111'],
    'tečky' => ['731.000.111'],
    'lomítka' => ['731/000/111'],
    'nezlomitelné mezery' => ["731\u{00A0}000\u{202F}111"],
    've větě' => ['Volejte na 731 000 111, prosím.'],
    'číslo jako int' => [[['phone' => 731000111]]],
    'v klíči' => [[['731000111' => true]]],
]);

// Křestní jméno je v adrese samostatný úsek (`jan.novak`), proto ho e-mail ohlásí taky.
it('najde e-mail i jméno, celé i samotné příjmení nebo křestní jméno', function (mixed $payload, array $found) {
    expect(PersonalData::found($payload, personalValues()))->toBe($found);
})->with([
    'e-mail velkými písmeny' => ['Jan.Novak@Example.CZ', ['Jan', 'jan.novak@example.cz']],
    'e-mail v URL' => ['https://example.cz/kontakt?email=jan.novak@example.cz&x=1', ['Jan', 'jan.novak@example.cz']],
    'e-mail v URL kódovaný' => ['mailto:jan.novak%40example.cz', ['Jan', 'jan.novak@example.cz']],
    'e-mail v klíči' => [['jan.novak@example.cz' => 'ok'], ['Jan', 'jan.novak@example.cz']],
    'celé jméno' => ['Píše Jan Novák.', ['Jan Novák', 'Jan', 'Novák']],
    'samotné příjmení' => ['Volal pan novák', ['Novák']],
    'samotné křestní jméno' => [['author' => 'Jan'], ['Jan']],
]);

it('prohledá kolekci, JSON v řetězci i objekty', function (mixed $payload) {
    expect(PersonalData::found($payload, personalValues()))->not->toBe([]);
})->with([
    'kolekce' => fn () => collect([['payload' => ['phone' => '+420731000111']]]),
    'JSON v řetězci s escapovaným písmenem' => [json_encode(['name' => 'Novák'])],
    'JSON v JSON' => [json_encode(['input' => json_encode(['from' => '731000111'])])],
    'stdClass' => fn () => (object) ['email' => 'jan.novak@example.cz'],
    'JsonSerializable' => fn () => new class implements JsonSerializable
    {
        public function jsonSerialize(): mixed
        {
            return ['phone' => '731 000 111'];
        }
    },
]);

it('nenajde krátký podřetězec, delší číslo, jiné slovo ani číslice v UUID', function (mixed $payload) {
    expect(PersonalData::found($payload, personalValues()))->toBe([]);
})->with([
    'krátký podřetězec' => ['731'],
    'kus čísla' => ['731 000'],
    'delší číslo' => ['17310001112'],
    'jiné číslo s předvolbou' => ['+420 731 000 112'],
    'jiný pád' => ['Nováková, Janek'],
    'UUID s číslicemi čísla' => ['01987310-0011-7000-8000-731000111000'],
    'UUID uvnitř textu' => ['room/01987310-0011-7000-8000-000731000111/messages'],
    'UUID v JSON' => [json_encode(['room_id' => '01987310-0011-7000-8000-000731000111'])],
    'událost s ID a kanálem' => fn () => [['type' => 'room.message_received', 'aggregate_id' => (string) Str::uuid7(), 'payload' => ['room_id' => (string) Str::uuid7(), 'channel' => 'sms']]],
]);

it('neznámý objekt odmítne, aby nic neprošlo potichu', function () {
    expect(fn () => PersonalData::found(new ArrayObject(['phone' => '731000111']), personalValues()))
        ->toThrow(InvalidArgumentException::class, 'Osobní údaje v ArrayObject hledat neumím');
});

it('hledá slovenské národní číslo s výslovným regionem i bez kontextu firmy', function () {
    expect(PersonalData::found('telefon +421905123456', ['0905 123 456'], 'SK'))->toBe(['+421905123456']);
});
