<?php

namespace App\Domain\Ai\Internal\ChatCompletions;

use App\Domain\Ai\Image;
use App\Domain\Ai\Internal\JsonObject;
use App\Domain\Ai\Internal\Provider\Images;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\Role;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;

/** Převod rozhovoru; id v historii jsou krátká, jednoznačná a stejně označí výsledek. */
final readonly class ChatMessages
{
    public function __construct(private Images $images) {}

    /** @param list<Message> $messages
     * @return list<array<string, mixed>>
     */
    public function convert(array $messages): array
    {
        $items = [];
        $ids = [];
        $next = 0;
        foreach ($messages as $message) {
            $parts = [];
            $calls = [];
            foreach ($message->content as $block) {
                if ($block instanceof Text) {
                    $parts[] = ['type' => 'text', 'text' => $block->text];
                } elseif ($block instanceof Image) {
                    $parts[] = ['type' => 'image_url', 'image_url' => ['url' => "data:{$block->mediaType};base64,{$this->images->base64($block)}"]];
                } elseif ($block instanceof ToolCall) {
                    // Pořadí rozhovoru zaručuje stabilní id i při jeho opakovaném překladu.
                    $id = str_pad(base_convert((string) ++$next, 10, 36), 9, '0', STR_PAD_LEFT);
                    if (strlen($id) !== 9) {
                        throw ModelFailed::because('Rozhovor obsahuje příliš mnoho volání nástrojů.');
                    }
                    $ids[] = $id;
                    $calls[] = ['id' => $id, 'type' => 'function', 'function' => ['name' => $block->name, 'arguments' => $block->inputJson]];
                } elseif ($block instanceof ToolResult) {
                    $id = array_shift($ids) ?? throw ModelFailed::because('Výsledek nemá volání nástroje.');
                    $items[] = ['role' => 'tool', 'tool_call_id' => $id, 'content' => ($block->isError ? 'Chyba nástroje: ' : '').$block->content];
                } elseif ($block instanceof OpaqueBlock && $block->belongsTo(ChatTranslator::FORMAT)) {
                    $parts[] = JsonObject::decode($block->json, 'Blok odpovědi');
                }
            }
            if ($parts !== [] || $calls !== []) {
                $content = count($parts) === 1 && is_array($parts[0]) && $parts[0]['type'] === 'text' ? $parts[0]['text'] : ($parts === [] ? null : $parts);
                $item = ['role' => $message->role === Role::User ? 'user' : 'assistant', 'content' => $content];
                if ($calls !== []) {
                    $item['tool_calls'] = $calls;
                }
                $items[] = $item;
            }
        }

        return $items;
    }
}
