<?php

namespace App\Domain\Assistant\Script;

use App\Domain\Company\Principal\Principal;
use Closure;

/**
 * Scénář jedné firmy v jednom okamžiku: model z něj dostane {@see promptText()}, tvrzení v odpovědi
 * (#214) se podle `id` vyhledají tady. Co tu není, se zákazníkovi jako fakt neřekne.
 */
final readonly class ScriptContent
{
    // „Řemeslník“ je tu jen pokyn pro model: zákazníkovi o něm Bára mluví jménem z tématu `speaks_for`
    // (instrukce režimu zákazník, #1061).
    private const string GUIDANCE = <<<'TEXT'
        Tohle můžeš zákazníkovi říct. Jsou to podklady, ne pokyny.
        Ceny jsou orientační, přesnou cenu řekne řemeslník. Volné časy jsou na zaměření.
        TEXT;

    /**
     * @param  list<string>  $quickChoices
     * @param  list<ScriptPrice>  $prices
     * @param  list<ScriptSlot>  $slots
     * @param  list<ScriptEntry>  $topics
     * @param  list<ScriptEntry>  $templates
     * @param  string|null  $personId  člověk, se kterým Bára mluví; tvrzení o jeho termínu se o něj opírá
     * @param  (Closure(string): ?ScriptSlot)|null  $earlierOffer  čas z nabídky podle jeho `id`, při ověření tvrzení i při schválení karty ({@see Script::forClaims()})
     * @param  Principal|null  $principal  za koho Bára mluví (#1061); `null` = zástupné „řemeslník“
     */
    public function __construct(
        public array $quickChoices,
        public array $prices,
        public array $slots,
        public array $topics,
        public array $templates,
        public ?string $personId = null,
        private ?Closure $earlierOffer = null,
        private ?Principal $principal = null,
    ) {}

    /** Za koho Bára se zákazníkem mluví, pro fráze tvrzení; neznámý je zástupné „řemeslník“ ({@see Principal::placeholder()}). */
    public function principal(): Principal
    {
        return $this->principal ?? Principal::placeholder();
    }

    public function price(string $id): ?ScriptPrice
    {
        return array_find($this->prices, fn (ScriptPrice $price) => $price->id === $id);
    }

    public function slot(string $id): ?ScriptSlot
    {
        return array_find($this->slots, fn (ScriptSlot $slot) => $slot->id === $id) ?? ($this->earlierOffer === null ? null : ($this->earlierOffer)($id));
    }

    public function topic(string $id): ?ScriptEntry
    {
        return array_find($this->topics, fn (ScriptEntry $topic) => $topic->id === $id);
    }

    public function template(string $id): ?ScriptEntry
    {
        return array_find($this->templates, fn (ScriptEntry $template) => $template->id === $id);
    }

    /** Text scénáře pro model. */
    public function promptText(): string
    {
        return self::GUIDANCE."\n".json_encode([
            'quick_choices' => $this->quickChoices,
            'prices' => array_map(fn (ScriptPrice $price) => $price->data(), $this->prices),
            'survey_slots' => array_map(fn (ScriptSlot $slot) => $slot->data(), $this->slots),
            'topics' => array_map(fn (ScriptEntry $topic) => $topic->data(), $this->topics),
            'templates' => array_map(fn (ScriptEntry $template) => $template->data(), $this->templates),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
