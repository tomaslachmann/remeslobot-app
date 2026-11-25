<?php

namespace App\Domain\Documents\Rendering;

/**
 * Uložené PDF dokladu k přečtení (#1453): otevřený stream a jméno souboru podle tištěného čísla dokladu
 * (`2026000015.pdf`).
 */
final readonly class RenderedPdfFile
{
    /** @param resource $stream volající ho zavře */
    public function __construct(public mixed $stream, public string $name) {}
}
