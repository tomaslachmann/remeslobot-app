<?php

namespace App\Domain\Ai;

use Closure;
use Illuminate\Support\Facades\Config;
use LogicException;

/**
 * Model s pevně danými odpověďmi pro testy. Nikam nevolá. Odpovědi vrací v pořadí, v jakém
 * byly připravené; text posílá do `$onText` po slovech, jako by se streamoval.
 *
 * Odpověď může být i funkce `fn (Prompt $prompt): Reply`, když závisí na vstupu
 * (např. na výsledku nástroje z předchozího kola).
 */
final class FakeModel implements Model
{
    /** @var list<Reply|Closure(Prompt): Reply> */
    private array $replies;

    /** @var list<Prompt> */
    private array $prompts = [];

    /**
     * @param  list<Reply|Closure(Prompt): Reply>  $replies
     */
    public function __construct(array $replies = [])
    {
        $this->replies = $replies;
    }

    /**
     * Nahradí model v aplikaci tímto fake. Záznam volání zůstává, mění se jen to, kdo odpovídá.
     *
     * @param  list<Reply|Closure(Prompt): Reply>  $replies
     */
    public static function swap(array $replies = []): self
    {
        $fake = new self($replies);

        app()->instance(self::class, $fake);
        Config::set('ai.driver', 'fake');

        return $fake;
    }

    /**
     * @param  Reply|Closure(Prompt): Reply  ...$replies
     */
    public function push(Reply|Closure ...$replies): self
    {
        array_push($this->replies, ...array_values($replies));

        return $this;
    }

    public function reply(Prompt $prompt, ?Closure $onText = null): Reply
    {
        $this->prompts[] = $prompt;

        $next = array_shift($this->replies)
            ?? throw new LogicException('FakeModel nemá připravenou další odpověď (volání č. '.count($this->prompts).').');

        $reply = $next instanceof Closure ? $next($prompt) : $next;

        if ($onText !== null) {
            foreach ($reply->content as $block) {
                if ($block instanceof Text) {
                    foreach (preg_split('/(?<=\s)/u', $block->text, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $chunk) {
                        $onText($chunk);
                    }
                }
            }
        }

        return $reply;
    }

    /**
     * Vstupy všech dosavadních volání, od prvního.
     *
     * @return list<Prompt>
     */
    public function prompts(): array
    {
        return $this->prompts;
    }

    /**
     * Kolik připravených odpovědí ještě nikdo nevyzvedl.
     */
    public function remaining(): int
    {
        return count($this->replies);
    }
}
