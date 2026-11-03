<?php

namespace Tests\Support\Arch;

/** Kontrola, že jádro logu nevětví chování podle druhu agregátu ani události. */
final class EventLogCore
{
    public static function hasForbiddenBranch(string $code): bool
    {
        // Komentáře mohou pravidlo citovat; tokenizace je odstraní bez zásahu do řetězců kódu.
        $code = implode('', array_map(
            fn (array|string $token): string => is_array($token)
                ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1])
                : $token,
            token_get_all($code),
        ));
        $subject = '(\$\w+\s*->\s*(?:(?:aggregate|name)\s*\(\s*\)|(?:aggregate_type|type)\b))';
        $literal = '(?:\'[^\']*\'|"[^"\\n]*")';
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
