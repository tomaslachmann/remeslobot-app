<?php

use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Documents\Totals\VatNote;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\Sent\ApprovedJobTitle;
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
 *
 * Název zakázky schválený řemeslníkem (#2004) v uvozovkách, bez skloňování:
 *
 * | Tvrzení | Text |
 * |---|---|
 * | název, částka s DPH, platnost | „Posílám vám nabídku k zakázce „Pokládka vinylu“ na 9 500 Kč s DPH, platí do 27. prosince. …“ |
 * | název bez částky | „Posílám vám nabídku k zakázce „Pokládka vinylu“, platí do 27. prosince. …“ |
 * | název delší než 40 znaků | zkrácený na 39 znaků a výpustku |
 * | zalomení řádku a mezery v názvu | jedna mezera, bez okrajových mezer |
 * | karta bez názvu, prázdný název | zpráva bez názvu |
 */

function quoteSentText(?LocalDate $until, ?int $payable, ?VatNote $tax, ?ApprovedJobTitle $title = null): string
{
    $claims = new TemplateClaims(QuoteMessageClaim::of($until, Timezone::fromName('Europe/Prague'), $payable, $tax, $title));

    return (new QuoteSentTemplate)->text($claims, new AssistantPersona('Bára', AssistantGender::Female, TradesmanAddress::Informal));
}

$link = 'Najdete ji tady a můžete ji tam rovnou přijmout: [odkaz do portálu]';

it('řekne částku a platnost', function () use ($link) {
    expect(quoteSentText(LocalDate::fromString('2026-12-27'), 950000, VatNote::NoVat))->toBe("Posílám vám nabídku na 9 500 Kč, platí do 27. prosince. {$link}");
});

it('bez platnosti neříká „platí do“ a nese větu o dani', function () use ($link) {
    expect(quoteSentText(null, 950000, VatNote::WithVat))->toBe("Posílám vám nabídku na 9 500 Kč s DPH. {$link}")
        ->and(quoteSentText(LocalDate::fromString('2026-12-27'), 950050, VatNote::WithoutVat))->toBe("Posílám vám nabídku na 9 500,50 Kč bez DPH, platí do 27. prosince. {$link}");
});

it('bez částky nebo bez věty o dani částku neřekne', function (?int $payable, ?VatNote $tax) use ($link) {
    expect(quoteSentText(LocalDate::fromString('2026-12-27'), $payable, $tax))->toBe("Posílám vám nabídku, platí do 27. prosince. {$link}");
})->with([
    'bez obojího' => [null, null],
    'bez věty o dani' => [950000, null],
    'bez částky' => [null, VatNote::WithVat],
]);

/** Schválený příkaz karty „Poslat nabídku?“ s náhledem `$preview`. */
function approvedQuoteCard(array $preview): ApprovedCommand
{
    return new ApprovedCommand('firma', 'clen', 'navrh', 'otisk', new SubjectRef('job', 'zakazka'), ['quote_id' => 'nabidka', 'preview' => $preview], ['decision' => 'approve'], 'klic');
}

it('řekne název zakázky ze schválené karty v uvozovkách před částkou', function () use ($link) {
    $title = ApprovedJobTitle::approved(approvedQuoteCard(['job_title' => 'Pokládka vinylu']));

    expect(quoteSentText(LocalDate::fromString('2026-12-27'), 950000, VatNote::WithVat, $title))->toBe("Posílám vám nabídku k zakázce „Pokládka vinylu“ na 9 500 Kč s DPH, platí do 27. prosince. {$link}")
        ->and(quoteSentText(LocalDate::fromString('2026-12-27'), null, null, $title))->toBe("Posílám vám nabídku k zakázce „Pokládka vinylu“, platí do 27. prosince. {$link}");
});

it('název zkrátí na pevný počet znaků a bílé znaky slije do mezery', function () {
    $long = ApprovedJobTitle::approved(approvedQuoteCard(['job_title' => str_repeat('Rekonstrukce ', 5)]));
    $exact = ApprovedJobTitle::shownOnCard(str_repeat('a', ApprovedJobTitle::MAX_LENGTH));

    expect($long?->text)->toBe('Rekonstrukce Rekonstrukce Rekonstrukce…')
        ->and(mb_strlen((string) $long?->text))->toBeLessThanOrEqual(ApprovedJobTitle::MAX_LENGTH)
        ->and($exact?->text)->toBe(str_repeat('a', ApprovedJobTitle::MAX_LENGTH))
        ->and(ApprovedJobTitle::shownOnCard("  Koupelna\n Nováková \t")?->text)->toBe('Koupelna Nováková');
});

it('karta bez názvu nebo s prázdným názvem název do zprávy nedá', function (array $preview) {
    expect(ApprovedJobTitle::approved(approvedQuoteCard($preview)))->toBeNull();
})->with([
    'bez názvu' => [[]],
    'prázdný' => [['job_title' => " \n "]],
    'ne text' => [['job_title' => 12]],
]);

it('název jde vyrobit jen továrnami, konstruktor je soukromý', function () {
    expect((new ReflectionClass(ApprovedJobTitle::class))->getConstructor()?->isPrivate())->toBeTrue();
});
