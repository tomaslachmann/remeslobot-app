<?php

namespace App\Domain\Rooms\Channels\Storefront\Authors;

use App\Domain\Rooms\AuthorKind;
use App\Support\Registry\NamedRegistry;

/**
 * Registr autorů zpráv výlohy (#1211): parťák, řemeslník, který píše sám, a zákazník, který svou zprávu
 * ve výloze vidí taky (#1815).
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
