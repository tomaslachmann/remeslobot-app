<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Stream\ToolCallDelta;
use App\Domain\Ai\Stream\ToolCallEnd;
use App\Domain\Ai\Stream\ToolCallStart;
use Closure;
use Illuminate\Support\Facades\Config;
use LogicException;

/**
 * Model s pevně danými odpověďmi pro testy. Nikam nevolá. Odpovědi vrací v pořadí, v jakém
 * byly připravené, a do `$onEvent` posílá události, jako by se streamovaly: text po slovech,
 * volání nástroje jako začátek, celý vstup a konec. `done` a `error` přidá záznam volání.
 *
 * Odpověď může být i funkce `fn (Prompt $prompt): Reply`, když závisí na vstupu
 * (např. na výsledku nástroje z předchozího kola).
 *
 * Volání s účelem, pro který test nastavil výchozí odpověď ({@see answering()}), dostane ji a připravené odpovědi
 * nespotřebuje: test, který o takové volání nestojí (třeba kontrola odpovědi řemeslníkovi, #1717), ho nemusí skriptovat.
 *
 * Odpověď ověří proti schématům promptu záznam volání, stejně jako u skutečného adaptéru.
 * Fake umí každé přemýšlení a úsilí.
 */
final class FakeModel implements Model
{
    /** @var list<Reply|Closure(Prompt): Reply> */
    private array $replies;

    /** @var list<Prompt> */
    private array $prompts = [];

    /** @var array<string, Reply> výchozí odpovědi podle účelu promptu */
    private array $answering = [];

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
        // Výchozí odpovědi drží fake v kontejneru (nový pro každý test), nový fake je převezme.
        $fake->answering = app(self::class)->answering;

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

    /**
     * Volání s účelem `$purpose` dostanou `$reply` a připravené odpovědi nespotřebují; `null` výchozí odpověď zruší.
     */
    public function answering(string $purpose, ?Reply $reply): self
    {
        if ($reply === null) {
            unset($this->answering[$purpose]);
        } else {
            $this->answering[$purpose] = $reply;
        }

        return $this;
    }

    public function reply(Prompt $prompt, ?Closure $onEvent = null): Reply
    {
        $this->prompts[] = $prompt;

        if (isset($this->answering[$prompt->purpose])) {
            return $this->answering[$prompt->purpose];
        }

        $next = array_shift($this->replies)
            ?? throw new LogicException('FakeModel nemá připravenou další odpověď (volání č. '.count($this->prompts).').');

        $reply = $next instanceof Closure ? $next($prompt) : $next;

        if ($onEvent !== null) {
            foreach (self::events($reply) as $event) {
                $onEvent($event);
            }
        }

        return $reply;
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort = null): void {}

    /**
     * @return list<Event>
     */
    private static function events(Reply $reply): array
    {
        $events = [];

        foreach ($reply->content as $index => $block) {
            if ($block instanceof Text) {
                foreach (preg_split('/(?<=\s)/u', $block->text, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $chunk) {
                    $events[] = new TextDelta($chunk);
                }
            } elseif ($block instanceof ToolCall) {
                array_push($events, new ToolCallStart($block->id, $index, $block->name), new ToolCallDelta($index, $block->inputJson), new ToolCallEnd($index));
            }
        }

        return $events;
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
