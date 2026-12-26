<?php

use App\Domain\Appointments\Appointment;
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
        // Jen potvrzení termínu. Připomenutí (`tomorrow_confirm`) stahuje totéž přeověření, ale posílá ho myšlení: uvolněný
        // přesun je jeho podnět a stažené připomenutí novému nebrání.
        'appointment_not_agreed' => Appointment::AGGREGATE,
    ];
    // U věcí, kterým modul teprve přidá další díl, zpráva po vrácené změně do té doby zůstane stažená a Bára se nezeptá.
    $exceptions = [
        'claim_lost_support' => 'Obecné přeověření tvrzení v odpovědi: které věci se tvrzení týká, říká druh tvrzení, a odpověď s ním vybírá modul věci podle tvrzení (nabídka `quote_id`). Nový druh tvrzení, který zprávu drží, tenhle test nehlídá.',
        'invoice_not_open' => 'Faktura: modul přidá díl B (#2448). Do té doby připomínka stažená omylem zapsanou platbou zůstane po stornu stažená.',
        'payment_question' => 'Faktura: modul přidá díl B (#2448).',
        'appointment_not_awaiting' => 'Vrátit se nemůže: zpráva nese verzi termínu, na kterou čekala, a verze jen roste. Čeká-li termín znovu, je to nové čekání s novou lhůtou a novou zprávou.',
        'offered_slots_taken' => 'Není to schválená věc, která se změnila: nabídnuté volné časy obsadil jiný termín a zpráva nic nepotvrzuje. Její stažení je podnět myšlení, které pošle novou nabídku s časy volnými teď; stará by jí konkurovala.',
        'paper_not_current' => 'Dokument: starší verzi dokumentu nejde vrátit (zahození ruší celý dokument), takže se nemá co vrátit (ADR 0050). Modul s otázkou přibude, až to půjde.',
    ];
    $silent = array_values(array_map(fn (Recheck $recheck): string => $recheck->name(), array_filter(app(Rechecks::class)->all(), fn (Recheck $recheck): bool => ! $recheck->askOnRetry())));
    $registered = app(ReturnedMatters::class)->names();

    expect(array_values(array_diff($silent, array_keys($matters), array_keys($exceptions))))->toBe([], 'Přeověření bez otázky nemá věc v registru vrácených změn ani výjimku s důvodem.')
        ->and(array_values(array_diff([...array_keys($matters), ...array_keys($exceptions)], $silent)))->toBe([], 'Výčet jmenuje přeověření, které neexistuje, nebo které se u opakování ptá „Poslat i tak?“.')
        ->and(array_values(array_diff($matters, $registered)))->toBe([], 'Věc není v registru vrácených změn.')
        ->and(array_intersect_key($matters, $exceptions))->toBe([], 'Přeověření má věc i výjimku.');
});
