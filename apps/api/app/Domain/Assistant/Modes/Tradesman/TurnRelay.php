<?php

namespace App\Domain\Assistant\Modes\Tradesman;

use App\Domain\Ai\StopReason;
use App\Domain\Ai\Stream\Done;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\Failed;
use App\Domain\Ai\Stream\Restarted;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Stream\ToolCallStart;
use App\Domain\Conversation\Stream\ConversationStream;
use App\Domain\Conversation\Stream\StreamMessage;
use App\Domain\Conversation\Stream\TextRetracted;

/**
 * Stream volání modelu do aplikace řemeslníka během tahu (návrh §1.7, #705). Přemýšlení a odpověď
 * se nesmí plést a co je co, rozhoduje jen to, jestli volání skončilo voláním nástroje; dopředu to
 * nikdo neví. Relé proto text volání drží a rozhodne až při jeho konci: `done` s důvodem volání
 * nástroje ho pošle jako přemýšlení (`thinking_delta`), jiné `done` jako odpověď (`text_delta`).
 * Při `error` se text zahodí, nedomyšlenou větu aplikace neuvidí; stejně tak text volání, které neskončilo
 * řádně (`max_tokens` a další: odpověď je useknutá nebo odmítnutá, #1727), jen `done` jde dál. Odpověď, kterou
 * jádro po řádném konci vrátí modelu (výtka, nález kontroly), už odtekla; to jádro oznámí {@see TextRetracted}
 * a relé ji pošle aplikaci, aby text stáhla. Volání nástrojů aplikace nevidí,
 * jejich výsledek přijde jako záznam rozhovoru.
 *
 * Tah, který sečetl peníze (`$withheld`, #923), text volání nepošle vůbec, ani jako přemýšlení: odpověď
 * přijde až po kontrole částek jako záznam rozhovoru a částka bez kontroly do aplikace nesmí. Stejně
 * zadrží text volání, které teprve volá nástroj ze seznamu režimu (`$withholding`, `get_total`): text
 * před součtem by mohl nést odhad částky. Pozná to podle `tool_call_start`, který přijde před `done`.
 * Konec volání (`done`, `error`) jde dál jako dosud.
 *
 * Když se spojení s modelem přeruší a volání začne znovu ({@see Restarted}, #83), relé začne taky znovu: držený text
 * i zadržení kvůli nástroji přerušeného pokusu zahodí. Aplikace se o tom nedozví, nic z pokusu nedostala.
 *
 * Předání je synchronní, ale nesmí brzdit čtení odpovědi modelu: jedno předání čeká nejvýš timeout
 * gateway (0,2 s) a relé je jedno na volání modelu, které předá nejvýš text a konec. Když je gateway
 * nepřevezme, aplikace dočte rozhovor po kurzoru `seq`.
 */
final class TurnRelay
{
    private string $pending = '';

    /** Volání, které právě běží, sahá po nástroji, který zadrží text své odpovědi. */
    private bool $callWithheld = false;

    /**
     * @param  bool  $withheld  tah už sečetl peníze: text žádného volání nejde proudem
     * @param  list<string>  $withholding  nástroje, jejichž volání zadrží text své odpovědi
     */
    public function __construct(
        private readonly ConversationStream $stream,
        private readonly string $companyId,
        private readonly string $userId,
        private readonly string $turnId,
        private readonly bool $withheld,
        private readonly array $withholding,
    ) {}

    public function __invoke(Event $event): void
    {
        if ($event instanceof TextDelta) {
            $this->pending .= $event->text;

            return;
        }

        if ($event instanceof Restarted) {
            $this->pending = '';
            $this->callWithheld = false;

            return;
        }

        if ($event instanceof ToolCallStart && in_array($event->name, $this->withholding, true)) {
            $this->callWithheld = true;
        }

        if ($event instanceof TextRetracted) {
            // Zadržený tah text proudem nepustil, nemá co stahovat.
            if (! $this->withholds()) {
                $this->publish(StreamMessage::turnEvent($this->turnId, $event));
            }

            return;
        }

        if ($event instanceof Done) {
            $this->release($event->stopReason);
        }

        if ($event instanceof Done || $event instanceof Failed) {
            $this->publish(StreamMessage::turnEvent($this->turnId, $event));
        }
    }

    private function withholds(): bool
    {
        return $this->withheld || $this->callWithheld;
    }

    /** Pošle držený text podle toho, jak volání skončilo. */
    private function release(StopReason $stopReason): void
    {
        $message = match ($stopReason) {
            StopReason::ToolCall => $this->thinking(),
            StopReason::EndTurn => $this->answer(),
            default => null,
        };

        if ($message !== null && ! $this->withholds()) {
            $this->publish($message);
        }
    }

    /**
     * Přemýšlení je text před voláním nástroje, jak ho model píše. K odpovědi ani k poslednímu bloku se uloží, jen když tah
     * žádnou odpověď nevrátil k přepsání a nesčítal peníze (`TurnThinking::kept()`).
     * TODO(#1717): stream posílá přemýšlení všech pokusů a stažení po výtce (`TextRetracted`) bere jen text odpovědi. V tahu
     * s vrácenou odpovědí se přitom neuloží žádné přemýšlení, ani pokusu, který prošel: řemeslník během tahu vidí úvahu
     * všech pokusů (i nezkontrolovanou) a po znovunačtení rozhovoru zmizí celá.
     *
     * @return array<string, mixed>|null
     */
    private function thinking(): ?array
    {
        $text = trim($this->pending);

        return $text === '' ? null : StreamMessage::thinkingDelta($this->turnId, $text);
    }

    /** @return array<string, mixed>|null */
    private function answer(): ?array
    {
        return $this->pending === '' ? null : StreamMessage::turnEvent($this->turnId, new TextDelta($this->pending));
    }

    /** @param  array<string, mixed>  $message */
    private function publish(array $message): void
    {
        $this->stream->publish($this->companyId, $this->userId, $message);
    }
}
