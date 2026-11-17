<?php

namespace App\Domain\Push\Categories;

use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Push\PushServiceProvider;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Registr kategorií oznámení podle druhu návrhu (pod {@see PushServiceProvider::CATEGORIES}).
 *
 * @extends NamedRegistry<PushCategory>
 */
final class PushCategories extends NamedRegistry
{
    /** Každý druh návrhu má kategorii oznámení. */
    public function assertCovers(ProposalTypes $types): void
    {
        foreach ($types->names() as $name) {
            if ($this->find($name) === null) {
                throw new LogicException("Druh návrhu {$name} nemá kategorii oznámení.");
            }
        }
    }

    /** Věta z obsahu návrhu (`payload.text`), nebo `null`: jediné místo, odkud kategorie větu z obsahu berou. */
    public static function payloadText(OpenProposal $open): ?string
    {
        $text = $open->proposal->payload['text'] ?? null;

        return is_string($text) && $text !== '' ? $text : null;
    }

    protected function kind(): string
    {
        return 'Kategorie oznámení';
    }

    protected function type(): string
    {
        return PushCategory::class;
    }
}
