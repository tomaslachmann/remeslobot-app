<?php

namespace App\Domain\Quotes\Messages\Sent\JobTitle;

/**
 * Název zakázky ve znění zprávy na kartě „Poslat nabídku?“ (`preview.message`), kterou řemeslník teprve schvaluje
 * (#2004): text jen ukáže, nic neodesílá. Zkrácený stejně jako schválený název ({@see JobTitleText}), takže karta
 * ukáže, co po souhlasu odejde. Arch ho pouští jen do náhledu karty, který nic neposílá; odeslání bere název jen
 * ze schváleného příkazu ({@see ApprovedJobTitle}).
 */
final readonly class ProposedJobTitle
{
    private function __construct(public string $text) {}

    /** Název zakázky `$title` pro náhled; `null`, když po úpravě nic nezbude. */
    public static function of(string $title): ?self
    {
        $text = JobTitleText::shortened($title);

        return $text === null ? null : new self($text);
    }
}
