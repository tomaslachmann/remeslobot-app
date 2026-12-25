<?php

namespace App\Domain\CustomerPortal\Page;

/** Odeslaný dokument na stránce portálu (#2288): název a PDF verze, kterou zákazník dostal. */
final readonly class PortalPaper
{
    public function __construct(public string $versionId, public string $title, public bool $pdfReady) {}
}
