<?php

namespace App\Domain\Crystallization\Values\Job;

use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Values\StructuredValue;

/**
 * Otevřená zakázka člověka bloku (#1163): její `job_id` a název, kterým ji řemeslník v otázce
 * pozná, a člověk, pro kterého ji kód doplnil. Vyplní ji jen kód po domluvení, model ji nevidí
 * ({@see SentenceSlots::$codeFields}).
 */
final readonly class JobValue extends StructuredValue
{
    public const string NAME = 'job';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return [
            'job_id' => ['type' => 'string', 'description' => 'id otevřené zakázky člověka'],
            'title' => ['type' => 'string', 'description' => 'název zakázky'],
            'person_id' => ['type' => 'string', 'description' => 'id člověka, pro kterého kód zakázku doplnil'],
        ];
    }

    protected function nonEmpty(): array
    {
        return ['job_id'];
    }

    protected function referenceField(): string
    {
        return 'job_id';
    }
}
