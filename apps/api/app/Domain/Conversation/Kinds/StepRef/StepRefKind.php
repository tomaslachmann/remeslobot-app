<?php

namespace App\Domain\Conversation\Kinds\StepRef;

use App\Domain\Actions\PayloadFields;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\Aside;
use App\Domain\Conversation\Kinds\AsideGroup;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryFacts;
use App\Domain\Conversation\Kinds\EntryView;

/**
 * Krok parťáka v rozhovoru (CONTEXT: Krok): odkaz `step_id`, prázdný obsah. Aplikace krok čte z deníku,
 * záznam je jen jeho místo v rozhovoru. Model dostane, co Bára udělala, komu a s jakým stavem
 * ({@see StepFacts}); je to krok stranou řeči ({@see Aside}), takže dávka kroků řeč řemeslníka z okna
 * historie nevytlačí ani nespustí shrnutí.
 */
final readonly class StepRefKind implements Aside, EntryFacts
{
    public const string NAME = 'step_ref';

    public function __construct(private StepFacts $facts) {}

    public function group(): AsideGroup
    {
        return AsideGroup::Steps;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function author(): EntryAuthor
    {
        return EntryAuthor::Assistant;
    }

    public function validate(EntryContent $content): void
    {
        $content->assertRefs(['step']);
        PayloadFields::only($content->body, [], [], EntryContent::INVALID);
    }

    public function view(ConversationEntry $entry): EntryView
    {
        return new EntryView;
    }

    public function facts(array $entries): array
    {
        return $this->facts->of($entries);
    }
}
