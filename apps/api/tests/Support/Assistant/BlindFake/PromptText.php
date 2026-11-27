<?php

namespace Tests\Support\Assistant\BlindFake;

use App\Domain\Ai\Image;
use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;

/**
 * Všechno, co skutečný model v promptu vidí: stabilní prefix, systém, definice nástrojů a bloky zpráv
 * (text, výsledky nástrojů i dřívější volání) a schéma výstupu. Slepý fake z toho smí brát identifikátory.
 */
final readonly class PromptText
{
    private function __construct(public string $text) {}

    public static function of(Prompt $prompt): self
    {
        $parts = [$prompt->system];

        foreach ($prompt->stablePrefix as $segment) {
            $parts[] = $segment->text;
        }

        foreach ($prompt->tools as $tool) {
            array_push($parts, $tool->name, $tool->description, $tool->parametersSchema);
        }

        foreach ($prompt->messages as $message) {
            array_push($parts, ...self::blocks($message));
        }

        if ($prompt->outputSchema !== null) {
            array_push($parts, $prompt->outputSchema->name, $prompt->outputSchema->schema);
        }

        $text = implode("\n", $parts);

        // JSON ve výsledcích escapuje lomítka (`people\/…`); model je čte jako obyčejná.
        return new self($text."\n".str_replace('\/', '/', $text));
    }

    /** Je `$value` v promptu (bez ohledu na velikost písmen)? */
    public function contains(string $value): bool
    {
        return stripos($this->text, $value) !== false;
    }

    /**
     * @return list<string>
     */
    private static function blocks(Message $message): array
    {
        $texts = [];

        foreach ($message->content as $block) {
            if ($block instanceof Text) {
                $texts[] = $block->text;
            } elseif ($block instanceof ToolResult) {
                $texts[] = $block->content;
            } elseif ($block instanceof ToolCall) {
                array_push($texts, $block->id, $block->inputJson);
            } elseif (! $block instanceof Image) {
                $texts[] = json_encode($block->toCanonical(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
            }
        }

        return $texts;
    }
}
