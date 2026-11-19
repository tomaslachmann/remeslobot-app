<?php

namespace App\Domain\Rooms\Channels\Storefront\Authors;

use App\Domain\Rooms\AuthorKind;
use App\Support\Registry\NamedRegistry;

/**
 * Registr autorů odchozích zpráv výlohy (#1211): parťák a řemeslník, který píše sám. Zákazník
 * svou zprávu ve výloze nevidí, proto pro něj modul není.
 *
 * @extends NamedRegistry<StorefrontAuthor>
 */
final class StorefrontAuthors extends NamedRegistry
{
    public function of(AuthorKind $kind): StorefrontAuthor
    {
        return $this->get($kind->value);
    }

    protected function kind(): string
    {
        return 'Autor zprávy výlohy';
    }

    protected function type(): string
    {
        return StorefrontAuthor::class;
    }
}
