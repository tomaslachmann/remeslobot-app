<?php

namespace App\Domain\Ai;

use InvalidArgumentException;

/**
 * Jedna zpráva rozhovoru s modelem. Uživatel posílá text, obrázky a výsledky nástrojů, model
 * text, volání nástrojů a bloky, kterým doména nerozumí.
 */
final readonly class Message
{
    /** Které bloky smí ve zprávě které role. Jediný seznam druhů bloků; čte ho i kodek. */
    public const array ALLOWED = [
        'user' => [Text::class, ToolResult::class, Image::class],
        'assistant' => [Text::class, ToolCall::class, OpaqueBlock::class],
    ];

    /**
     * @param  list<Block>  $content
     */
    public function __construct(
        public Role $role,
        public array $content,
    ) {
        foreach ($content as $block) {
            if (! in_array($block::class, self::ALLOWED[$role->value], true)) {
                throw new InvalidArgumentException(sprintf('Blok `%s` nepatří do zprávy role `%s`.', $block::kind(), $role->value));
            }
        }
    }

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
     * Id volání nástrojů ve zprávě, v pořadí.
     *
     * @return list<string>
     */
    public function toolCallIds(): array
    {
        return array_values(array_map(fn (ToolCall $call) => $call->id, array_filter($this->content, fn (Block $block) => $block instanceof ToolCall)));
    }
}
