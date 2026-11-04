<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Member;

use App\Domain\Users\Consents\Consents;
use App\Domain\Users\Consents\GivenConsents;
use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\RegistrationScreen;
use App\Domain\Users\LegalDocuments\TextReference;

/**
 * Všechny povinné souhlasy v aktuálním znění a aktuální texty obrazovky registrace, jak je při
 * registraci pošle aplikace: řemeslník seedu je registrovaný stejně jako skutečný.
 */
final readonly class CurrentConsents
{
    public function __construct(
        private Consents $consents,
        private RegistrationScreen $screen,
    ) {}

    public function given(): GivenConsents
    {
        $references = [];
        foreach ($this->consents->all() as $consent) {
            $references[$consent->name()] = self::reference($consent->current());
        }

        return new GivenConsents($references, self::reference($this->screen->current()));
    }

    private static function reference(LegalText $text): TextReference
    {
        return new TextReference($text->version, $text->hash());
    }
}
