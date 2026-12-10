<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Files\Events\LinksJobFromPayload;

/**
 * Společné pro události dokladu: druh agregátu, payload jen s vazbou na zakázku nebo člověka ({@see DocumentOwner})
 * a jménem typu dokladu (obsah dokladu je osobní údaj) a typovaná vazba `job_id` z payloadu
 * ({@see LinksJobFromPayload}), aby doklad se zakázkou byl na časové ose zakázky. Třída s touto vlastností
 * implementuje {@see LinksAggregates}.
 */
trait BelongsToDocument
{
    use LinksJobFromPayload;

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'document';
    }

    public function payload(): array
    {
        return [...DocumentOwner::fields(), 'doc_type' => Field::code()];
    }
}
