<?php

namespace App\Domain\Actions\Risk\FreeForUser;

/**
 * Značka třídy rizika „volná za uživatele“ ({@see FreeForUserRisk}): zápis bez dopadu ven, který
 * parťák v rozhovoru s řemeslníkem udělá rovnou (kontakty a zakázky). Patří sem i zavření předání
 * podle řemeslníkovy odpovědi v rozhovoru (#616): akce sama nic neposílá, jen zapíše, co řekl.
 */
interface FreeForUser {}
