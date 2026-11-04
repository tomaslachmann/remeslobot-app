<?php

namespace App\Domain\Ai\Internal\Provider;

use App\Domain\Ai\ToolResult;

final class ToolOutput
{
    /** Formáty bez příznaku chyby ji označí v textu výsledku nástroje. */
    public static function text(ToolResult $result): string
    {
        return ($result->isError ? 'Chyba nástroje: ' : '').$result->content;
    }
}
