<?php

namespace App\Domain\Documents\Pdf;

use RuntimeException;

/**
 * PDF nevzniklo. Zpráva nenese data dokladu: diagnostika rendereru může citovat hodnoty ze
 * šablony i z dat, proto je zvlášť v {@see self::$diagnostics} pro ladění šablony a do zprávy ani
 * do logu nepatří.
 */
final class RenderFailed extends RuntimeException
{
    public function __construct(string $message, public readonly string $diagnostics = '')
    {
        parent::__construct($message);
    }
}
