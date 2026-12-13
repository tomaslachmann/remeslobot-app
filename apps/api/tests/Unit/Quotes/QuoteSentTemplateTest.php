<?php

use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\QuoteTaxNote;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;

/*
 * Text zprávy s odkazem na nabídku (#1994): částka s větou o dani z tvrzení, platnost jen když ji verze má; částku bez
 * pravdivé věty o dani zpráva neříká.
 *
 * | Tvrzení | Text |
 * |---|---|
 * | částka, platnost | „Posílám vám nabídku na 9 500 Kč, platí do 27. prosince. Najdete ji tady…“ |
 * | částka s DPH, bez platnosti | „Posílám vám nabídku na 9 500 Kč s DPH. Najdete ji tady…“ |
 * | částka bez DPH | „… na 9 500 Kč bez DPH, platí do …“ |
 * | bez částky | „Posílám vám nabídku, platí do 27. prosince. Najdete ji tady…“ |
 */

function quoteSentText(?LocalDate $until, ?int $payable, ?QuoteTaxNote $tax): string
{
    $claims = new TemplateClaims(QuoteMessageClaim::of($until, Timezone::fromName('Europe/Prague'), $payable, $tax));

    return (new QuoteSentTemplate)->text($claims, new AssistantPersona('Bára', AssistantGender::Female, TradesmanAddress::Informal));
}

$link = 'Najdete ji tady a můžete ji tam rovnou přijmout: [odkaz do portálu]';

it('řekne částku a platnost', function () use ($link) {
    expect(quoteSentText(LocalDate::fromString('2026-12-27'), 950000, QuoteTaxNote::NoVat))->toBe("Posílám vám nabídku na 9 500 Kč, platí do 27. prosince. {$link}");
});

it('bez platnosti neříká „platí do“ a nese větu o dani', function () use ($link) {
    expect(quoteSentText(null, 950000, QuoteTaxNote::WithVat))->toBe("Posílám vám nabídku na 9 500 Kč s DPH. {$link}")
        ->and(quoteSentText(LocalDate::fromString('2026-12-27'), 950050, QuoteTaxNote::WithoutVat))->toBe("Posílám vám nabídku na 9 500,50 Kč bez DPH, platí do 27. prosince. {$link}");
});

it('bez částky nebo bez věty o dani částku neřekne', function (?int $payable, ?QuoteTaxNote $tax) use ($link) {
    expect(quoteSentText(LocalDate::fromString('2026-12-27'), $payable, $tax))->toBe("Posílám vám nabídku, platí do 27. prosince. {$link}");
})->with([
    'bez obojího' => [null, null],
    'bez věty o dani' => [950000, null],
    'bez částky' => [null, QuoteTaxNote::WithVat],
]);
