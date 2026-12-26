<?php

use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\Outbound\Returned\ReturnedMatters;
use Tests\TestCase;

/*
 * Vrácená změna (ADR 0050) platí pro každou věc, o které schválená zpráva mluví. Přeověření, které zprávu stáhne bez
 * otázky „Poslat i tak?“, říká „věc se změnila“; když se změna vrátí, má se Bára zeptat. Kdo přidá takové přeověření,
 * musí tady říct, která věc v registru vrácených změn jeho zprávy řeší, nebo proč žádná. Bez toho by nový druh věci
 * pravidlo tiše obešel (review #2447 S2).
 */

uses(TestCase::class);

test('každé přeověření, které zprávu stahuje bez otázky, má věc v registru vrácených změn, nebo výjimku s důvodem', function () {
    // Přeověření => věc ({@see ReturnedMatter::name()}), která po vrácené změně řeší zprávy, které stáhlo.
    $matters = [
        'quote_not_awaiting' => 'quote',
    ];
    // Výčet se zkracuje s dalšími díly; do té doby u těchto věcí zpráva po vrácené změně zůstane stažená a Bára se nezeptá.
    $exceptions = [
        'claim_lost_support' => 'Obecné přeověření tvrzení v odpovědi: které věci se tvrzení týká, říká druh tvrzení, a odpověď s ním vybírá modul věci podle tvrzení (nabídka `quote_id`). Nový druh tvrzení, který zprávu drží, tenhle test nehlídá.',
        'invoice_not_open' => 'Faktura: modul přidá díl B (#2448). Do té doby připomínka stažená omylem zapsanou platbou zůstane po stornu stažená.',
        'payment_question' => 'Faktura: modul přidá díl B (#2448).',
        'appointment_not_agreed' => 'Termín: modul přidá díl C (#2449); po padlém přesunu se původní čas potvrdí rovnou podle dohody (výjimka v ADR 0050).',
        'appointment_not_awaiting' => 'Termín: posoudí díl C (#2449). Zprávu nese verze čekání termínu.',
        'paper_not_current' => 'Dokument: starší verzi dokumentu nejde vrátit (zahození ruší celý dokument), takže se nemá co vrátit (ADR 0050). Modul s otázkou přibude, až to půjde.',
        'offered_slots_taken' => 'Termín: posoudí díl C (#2449). Nabídnutý čas, který někdo obsadil, se uvolní jen rozhodnutím o cizím termínu.',
    ];
    $silent = array_values(array_map(fn (Recheck $recheck): string => $recheck->name(), array_filter(app(Rechecks::class)->all(), fn (Recheck $recheck): bool => ! $recheck->askOnRetry())));
    $registered = app(ReturnedMatters::class)->names();

    expect(array_values(array_diff($silent, array_keys($matters), array_keys($exceptions))))->toBe([], 'Přeověření bez otázky nemá věc v registru vrácených změn ani výjimku s důvodem.')
        ->and(array_values(array_diff([...array_keys($matters), ...array_keys($exceptions)], $silent)))->toBe([], 'Výčet jmenuje přeověření, které neexistuje, nebo které se u opakování ptá „Poslat i tak?“.')
        ->and(array_values(array_diff($matters, $registered)))->toBe([], 'Věc není v registru vrácených změn.')
        ->and(array_intersect_key($matters, $exceptions))->toBe([], 'Přeověření má věc i výjimku.');
});
