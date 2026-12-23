<?php

namespace App\Domain\Rooms\Outbound\TemplateWordings;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Firma schválila nebo zrušila vlastní znění šablony zprávy (#56). V payloadu je jen jméno šablony, text ne. */
final class TemplateWordingChanged implements EventType
{
    public function name(): string
    {
        return 'template_wording.changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'template_wording';
    }

    public function payload(): array
    {
        return ['template' => Field::code(), 'approved' => Field::boolean()];
    }
}
