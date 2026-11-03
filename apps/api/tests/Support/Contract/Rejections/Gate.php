<?php

namespace Tests\Support\Contract\Rejections;

use App\Domain\Actions\Rejection;

/** Rozhraní varianty v registru; implementace smí odmítnout jen proto, že to rozhraní deklaruje. */
interface Gate
{
    /** @throws Rejection */
    public function check(): void;
}
