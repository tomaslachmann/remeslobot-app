<?php

namespace App\Domain\Ai\Internal\Evals;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Message;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Role;
use App\Domain\Ai\Text;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Tool;
use Closure;
use InvalidArgumentException;
use stdClass;
use Symfony\Component\Yaml\Yaml;

/**
 * Jeden případ eval sady, načtený z YAML v `evals/cases`, v kanonickém formátu portu (nástroj
 * s `parameters_schema`, doménové důvody zastavení). Nese celý `Prompt` včetně přemýšlení,
 * úsilí, schématu odpovědi, paralelních volání a stabilního prefixu, aby eval běžel se stejnými
 * parametry jako režim. Formát je popsaný v ukázkovém případu `evals/cases/predstaveni-jako-ai.yaml`.
 */
final readonly class EvalCase
{
    public function __construct(
        public string $id,
        public string $description,
        public Prompt $prompt,
        public Expectations $expect,
    ) {}

    public static function fromFile(string $path): self
    {
        // Objekty jako objekty: schémata jdou modelu jako JSON a `{}` v nich musí zůstat `{}`.
        $raw = Yaml::parseFile($path, Yaml::PARSE_OBJECT_FOR_MAP);

        if (! $raw instanceof stdClass) {
            throw new InvalidArgumentException("{$path}: případ musí být YAML objekt.");
        }

        /** @var array<string, mixed> $data */
        $data = json_decode(json_encode($raw, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        $field = fn (string $key, mixed $value): InvalidArgumentException => new InvalidArgumentException(
            "{$path}: pole `{$key}` chybí nebo má špatný tvar (".get_debug_type($value).').'
        );

        $id = $data['id'] ?? null;
        $system = $data['system'] ?? null;
        $messages = $data['messages'] ?? null;
        $tools = $raw->tools ?? [];
        $expect = $data['expect'] ?? null;
        $description = $data['description'] ?? '';

        if (! is_string($id) || $id === '') {
            throw $field('id', $id);
        }
        if (! is_string($system)) {
            throw $field('system', $system);
        }
        if (! is_array($messages) || $messages === []) {
            throw $field('messages', $messages);
        }
        if (! is_array($tools)) {
            throw $field('tools', $tools);
        }
        if (! is_array($expect)) {
            throw $field('expect', $expect);
        }

        return new self(
            id: $id,
            description: is_string($description) ? trim($description) : '',
            prompt: new Prompt(
                system: $system,
                messages: array_values(array_map(fn (mixed $message) => self::message($message, $field), $messages)),
                purpose: Prompt::PURPOSE_EVAL,
                tools: array_values(array_map(fn (mixed $tool) => self::tool($tool, $field), $tools)),
                outputSchema: self::outputSchema($raw->output_schema ?? null, $field),
                effort: self::enum(Effort::class, 'effort', $data['effort'] ?? null, $field),
                thinking: self::enum(Thinking::class, 'thinking', $data['thinking'] ?? null, $field) ?? Thinking::Adaptive,
                parallelToolCalls: is_bool($data['parallel_calls'] ?? true) ? ($data['parallel_calls'] ?? true) : throw $field('parallel_calls', $data['parallel_calls']),
                stablePrefix: self::strings('stable_prefix', $data['stable_prefix'] ?? [], $field),
            ),
            expect: Expectations::fromArray($expect, $path),
        );
    }

    /**
     * @param  Closure(string, mixed): InvalidArgumentException  $field
     */
    private static function message(mixed $message, Closure $field): Message
    {
        if (! is_array($message) || ! is_string($message['content'] ?? null)) {
            throw $field('messages', $message);
        }

        $role = Role::tryFrom(is_string($message['role'] ?? null) ? $message['role'] : '')
            ?? throw $field('messages.role', $message['role'] ?? null);

        return new Message($role, [new Text($message['content'])]);
    }

    /**
     * @param  Closure(string, mixed): InvalidArgumentException  $field
     */
    private static function tool(mixed $tool, Closure $field): Tool
    {
        if (! $tool instanceof stdClass || ! is_string($tool->name ?? null) || ! is_string($tool->description ?? null) || ! ($tool->parameters_schema ?? null) instanceof stdClass || ! is_bool($tool->strict ?? false)) {
            throw $field('tools', $tool);
        }

        return new Tool($tool->name, $tool->description, json_encode($tool->parameters_schema, JSON_THROW_ON_ERROR), $tool->strict ?? false);
    }

    /**
     * @param  Closure(string, mixed): InvalidArgumentException  $field
     */
    private static function outputSchema(mixed $schema, Closure $field): ?OutputSchema
    {
        if ($schema === null) {
            return null;
        }

        if (! $schema instanceof stdClass || ! is_string($schema->name ?? null) || ! ($schema->schema ?? null) instanceof stdClass) {
            throw $field('output_schema', $schema);
        }

        return new OutputSchema($schema->name, json_encode($schema->schema, JSON_THROW_ON_ERROR));
    }

    /**
     * @template T of Effort|Thinking
     *
     * @param  class-string<T>  $enum
     * @param  Closure(string, mixed): InvalidArgumentException  $field
     * @return T|null
     */
    private static function enum(string $enum, string $key, mixed $value, Closure $field): Effort|Thinking|null
    {
        if ($value === null) {
            return null;
        }

        return (is_string($value) ? $enum::tryFrom($value) : null) ?? throw $field($key, $value);
    }

    /**
     * @param  Closure(string, mixed): InvalidArgumentException  $field
     * @return list<string>
     */
    private static function strings(string $key, mixed $value, Closure $field): array
    {
        if (! is_array($value) || ! array_is_list($value) || array_filter($value, fn (mixed $item) => ! is_string($item)) !== []) {
            throw $field($key, $value);
        }

        /** @var list<string> */
        return $value;
    }
}
