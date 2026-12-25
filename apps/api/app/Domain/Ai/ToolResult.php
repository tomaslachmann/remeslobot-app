<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonFields;
use InvalidArgumentException;
use stdClass;

/**
 * Výsledek nástroje, který volající vrací modelu. Páruje se s voláním přes `$toolCallId`.
 *
 * `$content` je text výsledku samotného volání, i s větou, kterou k němu připojil nástroj nebo brána (např. o čekající
 * kartě); JSON to tedy být nemusí. Vybavená paměť a rady jádra jsou zvlášť v `$notes` s původem, takže je z textu nikdo
 * nerozebírá (#2377). Model dostane obojí jako jeden text ({@see text()}).
 *
 * @phpstan-type Note array{origin: self::RECALLED|self::CORE, text: string}
 */
final readonly class ToolResult implements Block
{
    /** Poznámka je z paměti asistenta. */
    public const string RECALLED = 'recalled';

    /** Poznámku přidalo jádro tahu (rada, připomínka). */
    public const string CORE = 'core';

    /** @param  list<Note>  $notes  v pořadí, v jakém je model dostane */
    public function __construct(
        public string $toolCallId,
        public string $content,
        public bool $isError = false,
        public array $notes = [],
    ) {}

    /**
     * Totéž s další poznámkou na konci.
     *
     * @param  self::RECALLED|self::CORE  $origin
     */
    public function withNote(string $origin, string $text): self
    {
        return new self($this->toolCallId, $this->content, $this->isError, [...$this->notes, ['origin' => $origin, 'text' => $text]]);
    }

    /** Text, který dostane model: výsledek a za ním poznámky, oddělené prázdným řádkem. */
    public function text(): string
    {
        return implode("\n\n", [$this->content, ...array_column($this->notes, 'text')]);
    }

    public static function kind(): string
    {
        return 'tool_result';
    }

    public function toCanonical(): array
    {
        return [
            'tool_call_id' => $this->toolCallId,
            'content' => $this->content,
            'is_error' => $this->isError,
            ...($this->notes === [] ? [] : ['notes' => $this->notes]),
        ];
    }

    /** Záznam z doby před `notes` (#2377) klíč nemá a poznámky nese v `content`; text pro model je stejný. */
    public static function fromCanonical(stdClass $block): static
    {
        return new self(
            JsonFields::string($block, 'tool_call_id'),
            JsonFields::string($block, 'content'),
            JsonFields::bool($block, 'is_error'),
            property_exists($block, 'notes') ? array_map(self::note(...), JsonFields::objects($block, 'notes')) : [],
        );
    }

    /** @return Note */
    private static function note(stdClass $note): array
    {
        $origin = JsonFields::string($note, 'origin');

        return [
            'origin' => in_array($origin, [self::RECALLED, self::CORE], true) ? $origin : throw new InvalidArgumentException("Neznámý původ poznámky `{$origin}`."),
            'text' => JsonFields::string($note, 'text'),
        ];
    }
}
