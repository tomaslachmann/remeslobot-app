<?php

namespace App\Domain\People\Identifiers\Phone;

/** Telefonní region pro právě zpracovávanou firmu. */
interface PhoneRegion
{
    public function current(): string;
}
