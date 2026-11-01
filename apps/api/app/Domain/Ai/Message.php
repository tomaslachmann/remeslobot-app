<?php

namespace App\Domain\Ai;

/**
 * Jedna zpráva rozhovoru s modelem.
 */
final readonly class Message
{
    /**
     * @param  list<Text|ToolCall|ToolResult|OpaqueBlock>  $content
     */
    public function __construct(
        public Role $role,
        public array $content,
    ) {}

    public static function user(string $text): self
    {
        return new self(Role::User, [new Text($text)]);
    }

    /**
     * Odpověď modelu vrácená do rozhovoru beze změny (i s bloky, kterým nerozumíme, např. přemýšlení).
     */
    public static function assistant(Reply $reply): self
    {
        return new self(Role::Assistant, $reply->content);
    }

    public static function toolResults(ToolResult ...$results): self
    {
        return new self(Role::User, array_values($results));
    }

    /**
     * @return array{role: string, content: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'role' => $this->role->value,
            'content' => array_map(fn (Text|ToolCall|ToolResult|OpaqueBlock $block) => $block->toArray(), $this->content),
        ];
    }
}
