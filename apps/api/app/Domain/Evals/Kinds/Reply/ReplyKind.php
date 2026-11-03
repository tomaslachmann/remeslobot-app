<?php

namespace App\Domain\Evals\Kinds\Reply;

use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Role;
use App\Domain\Ai\Text;
use App\Domain\Evals\Cases\CaseFile;
use App\Domain\Evals\Cases\CaseKind;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Cases\Shape;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Druh `reply`: jedno volání modelu nad ručně napsaným promptem a kontroly odpovědi
 * (`expect`). Volání nástrojů se hodnotí, ale nespouští. Prompt je v kanonickém tvaru portu
 * (nástroj s `parameters_schema`, doménové důvody zastavení) se všemi parametry volání jako
 * v režimu; zprávy jsou zjednodušené na roli a text. Tvar popisuje `evals/README.md`.
 */
final readonly class ReplyKind implements CaseKind
{
    /** Pole `Promptu`, která čte kodek ({@see Codec::promptOptions()}). */
    private const array PROMPT_KEYS = ['tools', 'max_tokens', 'output_schema', 'effort', 'thinking', 'parallel_calls', 'stable_prefix'];

    public function __construct(private Container $container) {}

    public function name(): string
    {
        return 'reply';
    }

    public function parse(CaseFile $file): EvalCase
    {
        $file->assertKeys(['system', 'messages', 'expect', ...self::PROMPT_KEYS]);
        $data = $file->data;
        $system = $data['system'] ?? null;

        if (! is_string($system)) {
            throw Shape::invalid('system', $system, 'řetězec');
        }
        $messages = array_map(self::message(...), Shape::list($data['messages'] ?? null, 'messages', allowEmpty: false));

        return new ReplyCase(
            $file->id(),
            new Prompt($system, $messages, Prompt::PURPOSE_EVAL, ...Codec::promptOptions($file->raw)),
            ReplyExpectations::fromArray($data['expect'] ?? null),
            // Port se sestaví až při běhu: model je z konfigurace (`--model`) v tu chvíli.
            fn (): Model => $this->container->make(Model::class),
        );
    }

    private static function message(mixed $message): Message
    {
        if (! is_array($message) || ! is_string($message['content'] ?? null)) {
            throw Shape::invalid('messages', $message, 'objekt s `role` a textem `content`');
        }

        $role = Role::tryFrom(is_string($message['role'] ?? null) ? $message['role'] : '')
            ?? throw new InvalidArgumentException('`messages.role` má být `user` nebo `assistant`.');

        return new Message($role, [new Text($message['content'])]);
    }
}
