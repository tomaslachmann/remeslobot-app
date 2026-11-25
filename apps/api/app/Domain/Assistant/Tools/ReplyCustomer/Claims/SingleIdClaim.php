<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

/** Tvrzení se dvěma poli: jméno druhu a jeden povinný řetězec s identifikátorem. */
interface SingleIdClaim extends ClaimKind
{
    /** Jméno pole ve schématu modulu a v interním tvrzení. Společná větev ho modelu nabízí jako `id`. */
    public function idKey(): string;
}
