<?php

namespace Tests\Support\Arch;

/**
 * Kontrola, že jádro logu nevětví chování podle druhu agregátu ani události.
 * Registr se indexuje přes UniqueNames::index nebo parametr metody, ne výrazem druhu.
 */
final class EventLogCore
{
    public static function hasForbiddenBranch(string $code): bool
    {
        $code = PhpFiles::withoutComments($code);
        $subject = '(\$\w+(?:\s*\??->\s*\w+(?:\s*\([^()]*\))?)*?\s*\??->\s*(?:(?:aggregate|name)\s*\(\s*\)|(?:aggregate_type|aggregateType|type)\b))';
        $literal = '(?:\'[^\']+\'|"[^"\\n]+")';
        $patterns = [
            "~{$subject}\\s*[!=]==?\\s*{$literal}~",
            "~{$literal}\\s*[!=]==?\\s*{$subject}~",
            "~\\b(?:match|switch)\\s*\\(\\s*{$subject}~",
            "~\\bin_array\\s*\\(\\s*{$subject}~",
            "~\\[\\s*{$subject}\\s*\\]~",
            "~\\barray_key_exists\\s*\\(\\s*{$subject}\\s*,~",
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $code) === 1) {
                return true;
            }
        }

        return false;
    }
}
