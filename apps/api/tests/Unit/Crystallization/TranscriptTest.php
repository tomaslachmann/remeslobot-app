<?php

use App\Domain\Crystallization\Transcript\Transcript;
use App\Domain\Crystallization\Transcript\TranscriptSegment;

/*
 * Přepis okna a rozsah opravy. Rozsah se počítá v kódových bodech Unicode (NFC) nad přesně
 * tím textem segmentu, který dostal model; bílé znaky se neslučují ani neořezávají.
 */

test('rozsah opravy se počítá nad přesným textem segmentu', function (string $text, int $from, int $to, bool $inside) {
    expect((new TranscriptSegment('s1', $text))->contains($from, $to))->toBe($inside);
})->with([
    'celý text' => ['dvě hodiny', 0, 10, true],
    'za koncem' => ['dvě hodiny', 0, 11, false],
    'záporný začátek' => ['dvě hodiny', -1, 3, false],
    'prázdný rozsah' => ['dvě hodiny', 3, 3, false],
    'obrácený rozsah' => ['dvě hodiny', 5, 3, false],
    'jen mezera' => ['dvě hodiny', 3, 4, false],
    'znaky, ne bajty' => ['žluťoučký', 0, 9, true],
    'oprava za dvojitou mezerou nad surovým textem' => ['Novák  ne, Dvořák', 11, 17, true],
    'celý surový text i s dvojitou mezerou' => ['Novák  ne, Dvořák', 0, 17, true],
    'za koncem surového textu' => ['Novák  ne, Dvořák', 11, 18, false],
    'jen běh mezer' => ['Novák  ne, Dvořák', 5, 7, false],
    'okrajové mezery se počítají' => ['  dvě hodiny  ', 2, 14, true],
    'jen okrajové mezery' => ['  dvě hodiny  ', 12, 14, false],
    'tabulátor a pevná mezera jsou bílé znaky' => ["dvě\t\u{00A0}hodiny", 3, 5, false],
    'rozložené č je po NFC jeden znak' => ["c\u{030C}as", 0, 3, true],
    'rozložené č nemá čtvrtý znak' => ["c\u{030C}as", 0, 4, false],
]);

test('segment drží text v NFC, jak ho dostane model', function () {
    expect((new TranscriptSegment('s1', "c\u{030C}as"))->text)->toBe('čas');
});

test('segment s neplatným UTF-8 je chyba', function () {
    new TranscriptSegment('s1', "\xC3\x28");
})->throws(InvalidArgumentException::class, 'Segment s1 nemá platný text v UTF-8.');

test('přepis bez segmentu je chyba', function () {
    new Transcript([]);
})->throws(InvalidArgumentException::class, 'Přepis okna nemá žádný segment.');

test('segment v přepisu dvakrát je chyba', function () {
    new Transcript([new TranscriptSegment('s1', 'a'), new TranscriptSegment('s1', 'b')]);
})->throws(InvalidArgumentException::class, 'Segment s1 je v přepisu dvakrát.');
