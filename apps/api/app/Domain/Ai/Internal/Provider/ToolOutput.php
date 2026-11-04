<?php

namespace App\Domain\Ai\Internal\Provider;

use App\Domain\Ai\ToolResult;

final class ToolOutput
{
    public static function text(ToolResult $result): string
    {
        return ($result->isError ? 'Chyba nástroje: ' : '').$result->content;
    }
}
