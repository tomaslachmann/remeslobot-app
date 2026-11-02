<?php

namespace App\Domain\Ai\Internal\Evals;

use App\Domain\Ai\Message;
use App\Domain\Ai\Role;
use App\Domain\Ai\Text;
use App\Domain\Ai\Tool;
use InvalidArgumentException;
use stdClass;
use Symfony\Component\Yaml\Yaml;

/**
 * Jeden případ eval sady, načtený z YAML v `evals/cases`, v kanonickém formátu portu (nástroj
 * s `parameters_schema`, doménové důvody zastavení). Formát je popsaný v ukázkovém případu
 * `evals/cases/predstaveni-jako-ai.yaml`.
 */
final readonly class EvalCase
{
    /**
     * @param  list<Message>  $messages
     * @param  list<Tool>  $tools
     */
    public function __construct(
        public string $id,
        public string $description,
        public string $system,
        public array $messages,
        public array $tools,
        public Expectations $expect,
    ) {}

    public static function fromFile(string $path): self
    {
        // Objekty jako objekty: schéma parametrů jde modelu jako JSON a `{}` v něm musí zůstat `{}`.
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
            system: $system,
            messages: array_values(array_map(function (mixed $message) use ($field): Message {
                if (! is_array($message) || ! is_string($message['content'] ?? null)) {
                    throw $field('messages', $message);
                }

                $role = Role::tryFrom(is_string($message['role'] ?? null) ? $message['role'] : '')
                    ?? throw $field('messages.role', $message['role'] ?? null);

                return new Message($role, [new Text($message['content'])]);
            }, $messages)),
            tools: array_values(array_map(function (mixed $tool) use ($field): Tool {
                if (! $tool instanceof stdClass || ! is_string($tool->name ?? null) || ! is_string($tool->description ?? null) || ! ($tool->parameters_schema ?? null) instanceof stdClass || ! is_bool($tool->strict ?? false)) {
                    throw $field('tools', $tool);
                }

                return new Tool($tool->name, $tool->description, json_encode($tool->parameters_schema, JSON_THROW_ON_ERROR), $tool->strict ?? false);
            }, $tools)),
            expect: Expectations::fromArray($expect, $path),
        );
    }
}
