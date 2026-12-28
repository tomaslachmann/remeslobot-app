<?php

namespace App\Domain\Actions\Targets;

/**
 * Entita, které se úkon týká, jak ji deklaruje ten, kdo úkon provádí ({@see HasTargets}): z vlastních údajů a ze
 * záznamu, o kterém úkon je, nikdy z textu ani z ohniska přemýšlení.
 */
final readonly class Target
{
    public function __construct(
        public EntityRef $entity,
        public Relation $relation,
        public Certainty $certainty = Certainty::Exact,
    ) {}
}
