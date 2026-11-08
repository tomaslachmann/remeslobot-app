<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;

/**
 * Přemýšlení parťáka u jeho odpovědi (CONTEXT: Přemýšlení, #705): text psaný před voláním nástrojů
 * a jak dlouho trvalo. Aby sbalený řádek „Přemýšlela X s“ fungoval i po návratu do rozhovoru.
 */
final readonly class EntryThinking
{
    public const string FIELD = 'thinking';

    public function __construct(
        public string $text,
        public int $durationMs,
    ) {}

    /** @return array{text: string, duration_ms: int} */
    public function body(): array
    {
        return ['text' => $this->text, 'duration_ms' => $this->durationMs];
    }

    /**
     * Tvar pole v obsahu záznamu, textu nerozumí (ADR 0041).
     *
     * @param  array<string, mixed>  $body  obsah záznamu
     *
     * @throws Rejection
     */
    public static function validate(array $body): void
    {
        $thinking = PayloadFields::object($body, self::FIELD, EntryContent::INVALID);
        PayloadFields::only($thinking, ['text', 'duration_ms'], [], EntryContent::INVALID);
        PayloadFields::text($thinking, 'text', EntryContent::INVALID);
        PayloadFields::count($thinking, 'duration_ms', EntryContent::INVALID);
    }

    /**
     * Přemýšlení uložené v obsahu záznamu; `null`, když ho záznam nemá.
     *
     * @param  array<string, mixed>  $body  obsah záznamu
     */
    public static function stored(array $body): ?self
    {
        $thinking = $body[self::FIELD] ?? null;

        if (! is_array($thinking) || ! is_string($thinking['text'] ?? null) || ! is_int($thinking['duration_ms'] ?? null)) {
            return null;
        }

        return new self($thinking['text'], $thinking['duration_ms']);
    }
}
