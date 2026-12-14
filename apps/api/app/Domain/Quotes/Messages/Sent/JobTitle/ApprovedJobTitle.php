<?php

namespace App\Domain\Quotes\Messages\Sent\JobTitle;

use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Quotes\Messages\QuoteMessageClaim;

/**
 * Název zakázky ve zprávě o nabídce, která odchází, jako text schválený řemeslníkem (#2004, dodatek ADR 0041), vzor
 * jako schválená odpověď (`ApprovedReply`): karta „Poslat nabídku?“ nese název v náhledu (`preview.job_title`), takže
 * ho kryje otisk příkazu a podpis, a tento typ vznikne jen ze schváleného příkazu ({@see self::approved()}). Spolu
 * s názvem v náhledu karty ({@see ProposedJobTitle}) je to jediný text, který smí nést tvrzení šablony
 * ({@see QuoteMessageClaim}); `OutboundBoundaryTest` ho pouští jménem a Arch hlídá, kdo ho používá. Bez schválení
 * řemeslníkem (karta bez názvu, odeslání bez karty) název ve zprávě není.
 */
final readonly class ApprovedJobTitle
{
    private function __construct(public string $text) {}

    /** Název z náhledu schválené karty `$command` ({@see JobTitleText}); `null`, když ho karta nenese nebo je prázdný. */
    public static function approved(ApprovedCommand $command): ?self
    {
        $title = data_get($command->input, 'preview.'.JobTitleText::PREVIEW_KEY);
        $text = is_string($title) ? JobTitleText::shortened($title) : null;

        return $text === null ? null : new self($text);
    }
}
