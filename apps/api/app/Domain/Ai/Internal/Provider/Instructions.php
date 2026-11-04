<?php

namespace App\Domain\Ai\Internal\Provider;

use App\Domain\Ai\Prompt;

final class Instructions
{
    public static function of(Prompt $prompt): string
    {
        $parts = array_map(fn ($part) => $part->text, $prompt->stablePrefix);
        if ($prompt->system !== '') {
            $parts[] = $prompt->system;
        }

        return implode("\n\n", $parts);
    }
}
