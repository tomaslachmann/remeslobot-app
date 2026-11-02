<?php

namespace App\Domain\Ai\Internal\Evals;

use App\Domain\Ai\Internal\Canonical\PromptFields;
use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Role;
use App\Domain\Ai\Text;
use Closure;
use InvalidArgumentException;
use stdClass;
use Symfony\Component\Yaml\Yaml;

/**
 * Jeden případ eval sady, načtený z YAML v `evals/cases`, v kanonickém formátu portu (nástroj
 * s `parameters_schema`, doménové důvody zastavení). Nese celý `Prompt` včetně přemýšlení,
 * úsilí, schématu odpovědi, paralelních volání a stabilního prefixu, aby eval běžel se stejnými
 * parametry jako režim; tato pole čte {@see PromptFields} stejně jako kodek, chybějící klíč
 * nechá výchozí hodnotu `Promptu`. Zprávy jsou v YAML zjednodušené (role a text). Formát je
 * popsaný v ukázkovém případu `evals/cases/predstaveni-jako-ai.yaml`.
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
        if (! is_array($expect)) {
            throw $field('expect', $expect);
        }

        try {
            $options = PromptFields::withDefaults()->read($raw);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("{$path}: {$e->getMessage()}", previous: $e);
        }

        return new self(
            id: $id,
            description: is_string($description) ? trim($description) : '',
            prompt: new Prompt(
                $system,
                array_values(array_map(fn (mixed $message) => self::message($message, $field), $messages)),
                Prompt::PURPOSE_EVAL,
                ...$options,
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
}
