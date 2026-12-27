<?php

namespace App\Domain\Rules\Authorization;

/**
 * Jak se o úkonu dozví řemeslník ({@see Decision}, ADR 0051). Tichou podobu (`quiet`: vidět v aplikaci, bez push) přidá
 * druh dohody o komunikaci, až ji bude kdo říkat.
 */
enum Inform
{
    /** Oznámení a push: tak je to i bez dohody. */
    case Alert;

    /** Jen deník, žádné oznámení. */
    case Log;
}
