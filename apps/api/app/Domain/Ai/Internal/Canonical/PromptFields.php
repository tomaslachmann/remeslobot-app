<?php

namespace App\Domain\Ai\Internal\Canonical;

use App\Domain\Ai\CacheLifetime;
use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\JsonFields;
use App\Domain\Ai\Internal\JsonObject;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolUse;
use Closure;
use InvalidArgumentException;
use stdClass;

/**
 * Pole requestu, která `Prompt` nese vedle systému a zpráv: nástroje, limit tokenů, schéma
 * odpovědi, úsilí, přemýšlení, paralelní volání, stabilní prefix a smí-li model nástroje volat.
 * Jediné místo, kde se jejich kanonický tvar čte: kanonický záznam ({@see Codec}) i eval případ z YAML.
 */
final readonly class PromptFields
{
    private function __construct(private bool $allowMissing) {}

    /**
     * Kanonický záznam: klíče jsou, jak je kodek zapsal.
     */
    public static function canonical(): self
    {
        return new self(allowMissing: false);
    }

    /**
     * Ruční zápis (eval YAML): chybějící klíč nechá výchozí hodnotu `Promptu` a `Tool`.
     */
    public static function withDefaults(): self
    {
        return new self(allowMissing: true);
    }

    /**
     * Pojmenované argumenty konstruktoru `Prompt` kromě `system`, `messages` a `purpose`.
     *
     * @return array{tools?: list<Tool>, maxTokens?: ?int, outputSchema?: ?OutputSchema, effort?: ?Effort, thinking?: Thinking, parallelToolCalls?: bool, stablePrefix?: list<PrefixSegment>, toolUse?: ToolUse}
     *
     * @throws InvalidArgumentException když pole chybí nebo má špatný tvar
     */
    public function read(stdClass $request): array
    {
        /** @var array{tools?: list<Tool>, maxTokens?: ?int, outputSchema?: ?OutputSchema, effort?: ?Effort, thinking?: Thinking, parallelToolCalls?: bool, stablePrefix?: list<PrefixSegment>, toolUse?: ToolUse} */
        return $this->present($request, $this->fields($request));
    }

    /**
     * Klíče polí v kanonickém tvaru (`max_tokens`, `output_schema` …).
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->fields(new stdClass));
    }

    /**
     * Klíč => [pojmenovaný argument `Promptu`, čtení z `$request`].
     *
     * @return array<string, array{string, Closure(): mixed}>
     */
    private function fields(stdClass $request): array
    {
        return [
            'tools' => ['tools', fn () => array_map($this->tool(...), JsonFields::objects($request, 'tools'))],
            'max_tokens' => ['maxTokens', fn () => JsonFields::optionalInt($request, 'max_tokens')],
            'output_schema' => ['outputSchema', fn () => self::outputSchema(JsonFields::optionalObject($request, 'output_schema'))],
            'effort' => ['effort', fn () => self::effort(JsonFields::optionalString($request, 'effort'))],
            'thinking' => ['thinking', fn () => Thinking::tryFrom(JsonFields::string($request, 'thinking')) ?? throw new InvalidArgumentException('Neznámé přemýšlení.')],
            'parallel_calls' => ['parallelToolCalls', fn () => JsonFields::bool($request, 'parallel_calls')],
            'stable_prefix' => ['stablePrefix', fn () => $this->segments($request)],
            // Záznamy z doby před vynucenou odpovědí (#1068) klíč nemají: model nástroje volat smí.
            'tool_usage' => ['toolUse', fn () => property_exists($request, 'tool_usage') ? self::toolUse(JsonFields::string($request, 'tool_usage')) : ToolUse::Auto],
        ];
    }

    /**
     * Segmenty stabilního prefixu. V ručním zápisu (eval YAML) smí být segment i řetězec;
     * znamená krátkou cache.
     *
     * @return list<PrefixSegment>
     */
    private function segments(stdClass $request): array
    {
        return array_map(function (mixed $value): PrefixSegment {
            if (is_string($value)) {
                return $this->allowMissing
                    ? PrefixSegment::short($value)
                    : throw new InvalidArgumentException('Segment stabilního prefixu musí být objekt s textem a životností.');
            }

            return $value instanceof stdClass
                ? $this->segment($value)
                : throw new InvalidArgumentException('Segment stabilního prefixu musí být objekt nebo řetězec.');
        }, JsonFields::values($request, 'stable_prefix'));
    }

    private function segment(stdClass $segment): PrefixSegment
    {
        /** @var array{lifetime?: CacheLifetime} $lifetime */
        $lifetime = $this->present($segment, [
            'lifetime' => ['lifetime', fn () => self::lifetime(JsonFields::string($segment, 'lifetime'))],
        ]);

        return new PrefixSegment(JsonFields::string($segment, 'text'), ...$lifetime);
    }

    private static function lifetime(string $value): CacheLifetime
    {
        return CacheLifetime::tryFrom($value)
            ?? throw new InvalidArgumentException('Neznámá životnost segmentu prefixu.');
    }

    private function tool(stdClass $tool): Tool
    {
        /** @var array{strict?: bool} $strict */
        $strict = $this->present($tool, ['strict' => ['strict', fn () => JsonFields::bool($tool, 'strict')]]);

        return new Tool(
            JsonFields::string($tool, 'name'),
            JsonFields::string($tool, 'description'),
            JsonObject::encode(JsonFields::object($tool, 'parameters_schema')),
            ...$strict,
        );
    }

    /**
     * Přečte klíče, které v objektu jsou (v kanonickém záznamu všechny), jako pojmenované argumenty.
     *
     * @param  array<string, array{string, Closure(): mixed}>  $fields  klíč => [argument, čtení]
     * @return array<string, mixed>
     */
    private function present(stdClass $object, array $fields): array
    {
        $arguments = [];

        foreach ($fields as $key => [$argument, $read]) {
            if (! $this->allowMissing || property_exists($object, $key)) {
                $arguments[$argument] = $read();
            }
        }

        return $arguments;
    }

    private static function outputSchema(?stdClass $schema): ?OutputSchema
    {
        return $schema === null ? null : new OutputSchema(
            JsonFields::string($schema, 'name'),
            JsonObject::encode(JsonFields::object($schema, 'schema')),
        );
    }

    private static function toolUse(string $value): ToolUse
    {
        return ToolUse::tryFrom($value) ?? throw new InvalidArgumentException('Neznámé použití nástrojů.');
    }

    private static function effort(?string $effort): ?Effort
    {
        return $effort === null ? null : (Effort::tryFrom($effort) ?? throw new InvalidArgumentException('Neznámé úsilí.'));
    }
}
