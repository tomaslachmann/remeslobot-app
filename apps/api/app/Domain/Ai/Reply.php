<?php

namespace App\Domain\Ai;

/**
 * Celá odpověď modelu na jedno volání.
 */
final readonly class Reply
{
    /**
     * @param  list<Text|ToolCall|OpaqueBlock>  $content  bloky v pořadí, v jakém je model poslal
     * @param  string|null  $callId  id záznamu volání (`model_calls`); `null`, když se záznam neuložil (mimo tah)
     */
    public function __construct(
        public array $content,
        public StopReason $stopReason,
        public Usage $usage = new Usage,
        public ?string $callId = null,
    ) {}

    /**
     * Odpověď jen s textem (hlavně pro {@see FakeModel}).
     */
    public static function withText(string $text, ?Usage $usage = null): self
    {
        return new self([new Text($text)], StopReason::EndTurn, $usage ?? new Usage);
    }

    /**
     * Odpověď s voláním nástroje, volitelně s textem před ním (hlavně pro {@see FakeModel}).
     * Prázdná pole uvnitř vstupu se pošlou jako `[]`; prázdný objekt jde jen přes `ToolCall` s JSON.
     *
     * @param  array<string, mixed>  $input
     */
    public static function withToolCall(string $name, array $input, string $text = '', ?string $id = null, ?Usage $usage = null): self
    {
        $call = new ToolCall($id ?? 'call_fake_'.bin2hex(random_bytes(6)), $name, json_encode((object) $input, JSON_THROW_ON_ERROR));

        return new self(
            $text === '' ? [$call] : [new Text($text), $call],
            StopReason::ToolCall,
            $usage ?? new Usage,
        );
    }

    /**
     * Táž odpověď s id záznamu volání.
     */
    public function recordedAs(string $callId): self
    {
        return new self($this->content, $this->stopReason, $this->usage, $callId);
    }

    /**
     * Celý text odpovědi.
     */
    public function text(): string
    {
        return implode('', array_map(
            fn (Text $block) => $block->text,
            array_values(array_filter($this->content, fn ($block) => $block instanceof Text)),
        ));
    }

    /**
     * @return list<ToolCall>
     */
    public function toolCalls(): array
    {
        return array_values(array_filter($this->content, fn ($block) => $block instanceof ToolCall));
    }

    /**
     * Jména volaných nástrojů v pořadí odpovědi.
     *
     * @return list<string>
     */
    public function toolNames(): array
    {
        return array_map(fn (ToolCall $call) => $call->name, $this->toolCalls());
    }
}
