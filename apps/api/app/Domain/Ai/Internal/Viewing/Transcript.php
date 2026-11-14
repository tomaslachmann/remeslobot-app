<?php

namespace App\Domain\Ai\Internal\Viewing;

use App\Domain\Ai\Calls\CallRecord;
use App\Domain\Ai\Calls\MicroUsd;

/**
 * Jeden záznam volání modelu jako čitelný text pro `model:calls <id>`: údaje volání, systém,
 * nástroje, zprávy s výsledky nástrojů a odpověď. Čte kanonický tvar záznamu
 * ({@see CallRecord::readable()}) obecně: blok ukáže jako `[druh]` a jeho pole, takže nový
 * druh bloku ani nová verze formátu nepotřebuje změnu tady.
 */
final class Transcript
{
    private const string INDENT = '    ';

    /**
     * @param  array<string, mixed>  $record
     * @return list<string>
     */
    public static function of(array $record): array
    {
        /** @var array<string, mixed> $request */
        $request = is_array($record['request'] ?? null) ? $record['request'] : [];
        /** @var array<string, mixed>|null $response */
        $response = is_array($record['response'] ?? null) ? $record['response'] : null;

        $lines = ['Volání modelu '.self::scalar($record['id'] ?? null), ...self::summary($record), ''];
        $lines[] = 'Systém';
        $lines = [...$lines, ...self::indented(self::scalar($request['system'] ?? ''), 1), ''];

        $lines[] = 'Nástroje';
        foreach (self::items($request['tools'] ?? []) as $tool) {
            $lines = [...$lines, ...self::indented(self::hanging('- ', self::fields($tool)), 1)];
        }

        $lines = [...$lines, '', 'Zprávy'];
        foreach (self::items($request['messages'] ?? []) as $message) {
            $lines = [...$lines, ...self::indented(self::scalar($message['role'] ?? '?'), 1), ...self::blocks($message['content'] ?? [])];
        }

        $lines = [...$lines, '', 'Odpověď'];
        $lines = $response === null
            ? [...$lines, ...self::indented(self::responseDiscarded($record) ? '(odpověď přišla a byla zahozena)' : '(žádná nepřišla)', 1)]
            : [...$lines, ...self::blocks($response['content'] ?? [])];

        $rest = array_diff_key($request, array_flip(['format_version', 'purpose', 'system', 'tools', 'messages']));

        return [...$lines, '', 'Parametry volání', ...self::indented(self::fields(['format_version' => $request['format_version'] ?? null, ...$rest]), 1)];
    }

    /** @param array<string, mixed> $record */
    private static function responseDiscarded(array $record): bool
    {
        if (($record['status'] ?? null) !== 'failed') {
            return false;
        }
        if (($record['stop_reason'] ?? null) !== null) {
            return true;
        }
        foreach (['input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_short_tokens', 'cache_write_long_tokens'] as $field) {
            if (is_int($record[$field] ?? null) && $record[$field] > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return list<string>
     */
    private static function summary(array $record): array
    {
        $cost = $record['cost_microusd'] ?? null;
        $lines = [
            'Čas: '.self::scalar($record['created_at'] ?? '–'),
            'Firma: '.self::scalar($record['company_id'] ?? 'bez firmy (eval)'),
            'Účel: '.self::scalar($record['purpose'] ?? ''),
            'Model: '.self::scalar($record['provider'] ?? '').' / '.self::scalar($record['model'] ?? ''),
            'Stav: '.self::scalar($record['status'] ?? '').', důvod zastavení: '.self::scalar($record['stop_reason'] ?? '–'),
            sprintf(
                'Tokeny: vstup %s, výstup %s, čtení cache %s, zápis cache %s + %s (usage %s)',
                self::scalar($record['input_tokens'] ?? 0), self::scalar($record['output_tokens'] ?? 0),
                self::scalar($record['cache_read_tokens'] ?? 0), self::scalar($record['cache_write_short_tokens'] ?? 0),
                self::scalar($record['cache_write_long_tokens'] ?? 0), self::scalar($record['usage_state'] ?? '?'),
            ),
            'Útrata: '.(is_int($cost) ? MicroUsd::format($cost).' USD' : '?'),
            'Latence: '.self::scalar($record['latency_ms'] ?? '?').' ms, první text: '.self::scalar($record['first_text_ms'] ?? '–').' ms',
        ];

        return ($record['error'] ?? null) === null ? $lines : [...$lines, 'Chyba: '.self::scalar($record['error'])];
    }

    /**
     * @return list<string>
     */
    private static function blocks(mixed $content): array
    {
        $lines = [];

        foreach (self::items($content) as $block) {
            $kind = self::scalar($block['kind'] ?? '?');
            unset($block['kind']);
            $lines = [...$lines, ...self::indented(self::hanging("[{$kind}] ", self::fields($block)), 2)];
        }

        return $lines;
    }

    /**
     * Pole položky jako `klíč: hodnota`; text celý, ostatní jako JSON.
     *
     * @param  array<array-key, mixed>  $item
     */
    private static function fields(array $item): string
    {
        $fields = [];

        foreach ($item as $key => $value) {
            $fields[] = $key.': '.(is_string($value) ? $value : self::json($value));
        }

        return implode("\n", $fields);
    }

    /** Text s předponou na prvním řádku a ostatními řádky odsazenými pod ní. */
    private static function hanging(string $prefix, string $text): string
    {
        return $prefix.str_replace("\n", "\n".str_repeat(' ', mb_strlen($prefix)), $text);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function items(mixed $list): array
    {
        return is_array($list) ? array_values(array_filter($list, is_array(...))) : [];
    }

    /**
     * @return list<string>
     */
    private static function indented(string $text, int $level): array
    {
        return array_map(fn (string $line) => str_repeat(self::INDENT, $level).$line, explode("\n", $text));
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : self::json($value);
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
