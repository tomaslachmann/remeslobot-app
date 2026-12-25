<?php

namespace App\Domain\Assistant\Tools\Outcome;

use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;

/** Šablonu vykreslí režim. Bez vlastního klíče použije klíč odvozený z volání. */
final readonly class ToolTemplate
{
    /** @param  list<TemplateClaim>  $claims */
    public function __construct(
        public string $name,
        public array $claims = [],
        public ?string $key = null,
        public ?MessageLinkRef $link = null,
    ) {}
}
