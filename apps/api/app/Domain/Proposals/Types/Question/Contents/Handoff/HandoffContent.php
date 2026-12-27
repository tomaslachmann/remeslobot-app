<?php

namespace App\Domain\Proposals\Types\Question\Contents\Handoff;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\DiscountQuote\DiscountQuoteCommand;
use App\Domain\Proposals\Types\AnswerWakesThinking;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\ExplainsChoice;
use App\Domain\Proposals\Types\PayloadForModel;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\AnsweredBySentenceWhen;
use App\Domain\Proposals\Types\Question\Contents\Handoff\Payment\PaymentChoices;
use App\Domain\Proposals\Types\Question\Contents\Text\TextContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\Discounts;
use App\Domain\Quotes\QuoteNotSaved;
use App\Support\Registry\Named;

/**
 * Otázka s předáním (CONTEXT: Předání; rozhodnutí zakladatele 2. 11. 2026: řemeslník se
 * dozví, „co přesně se má stát, co kdo chtěl“): `{"kind": "handoff", …}`. Jen odkazy a kód,
 * žádná věta z kódu; text z nich složí aplikace. Řemeslník odpovídá vlastními slovy:
 *
 * - `reason`: kód důvodu (modul zálohy tahu, třeba `retries_exhausted`);
 * - `after_input_id`, `last_input_id`: rozsah vstupů subjektu, kdo co chtěl;
 * - `pending_tools`: volání nástrojů bez výsledku, co se mělo stát;
 * - `customer_notified`: dostane zákazník šablonu předání, nebo už reakci má (šablonu předání z dřívějška, na kterou
 *   pořád čeká, nebo pozdější odpověď), takže mu ji tah neposlal (#1182);
 * - `topic_kind`, `requested_discount_bp`, `requested_discount_amount`, `quote_id`: nepovinné, když to Bára předala sama
 *   tvrzením `handoff` (#629): o čem má řemeslník rozhodnout a jakou slevu zákazník chce (setiny procenta, nebo haléře, #2444).
 *   Téma je i téma rozhodnutí karty ({@see DecisionTopic}, #1181); záloha tahu ho nemá.
 * - `done_writes`, `waiting_cards`: nepovinné (#1726), co tah před neúspěchem stihl: jedna věta pro řemeslníka na zápis, který
 *   proběhl bez bloku v rozhovoru (třeba náklad), a id karet, které tah založil a které čekají; chybí, když tah nic takového neudělal.
 * - `quote_revision_id`: nepovinná verze nabídky (#64), ze které jsou volby: nová verze je jiná věc.
 * - `discount_options`: nepovinné volby s částkou (#64), které složil modul tématu nad odeslanou nabídkou: sleva
 *   v setinách procenta (`discount_bp`, 0 = bez slevy) nebo v haléřích (`discount_amount`), částka k zaplacení po ní v haléřích, měna a jak je to s daní
 *   (`tax_note`: „s DPH“, „bez DPH“, nebo prázdná, když daň není). Karta se podle tématu nevětví, možnosti
 *   jsou prostě tyhle volby.
 * - `payment`: nepovinné volby platby (#1522), které přidá modul tématu, když se zákazník ozval k úhradě nezaplacené
 *   faktury ({@see PaymentChoices}): „Zaplatil“, „Nezaplatil, připomeň“, „Zatím nepřipomínat“. Zákazníkovi se nepředávají.
 *   Karta s nimi se větou vyřizuje jako ťuknutím ({@see AnsweredBySentenceWhen}), ne zavřením předání v rozhovoru.
 *
 * Tah je v `proposals.turn_id`.
 */
final readonly class HandoffContent extends QuestionContentModule implements AnsweredBySentenceWhen, AnswerWakesThinking, ExplainsChoice, PayloadForModel
{
    public const string NAME = 'handoff';

    /** O čem má řemeslník rozhodnout (návrh §2.2): sdílený výčet témat rozhodnutí (#1181). */
    public const array TOPICS = DecisionTopic::TOPICS;

    /** Pole voleb s částkou (#64). */
    public const string DISCOUNT_OPTIONS = 'discount_options';

    private const int MAX_DISCOUNT_BP = 10000;

    /** Tvar polí, o jakou slevu z jaké verze nabídky zákazníkovi jde; tytéž údaje nese i otázka z `ask_tradesman` ({@see TextContent}, #1819). */
    public const array REQUEST = [
        'requested_discount_bp' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => self::MAX_DISCOUNT_BP],
        'requested_discount_amount' => ['type' => ['integer', 'null'], 'minimum' => 1],
        'quote_id' => PayloadSchema::NULLABLE_ID,
        'quote_revision_id' => PayloadSchema::NULLABLE_ID,
    ];

    public function name(): string
    {
        return self::NAME;
    }

    protected function shape(): array
    {
        return PayloadSchema::object([
            'kind' => PayloadSchema::names($this->name()),
            'reason' => PayloadSchema::TEXT,
            'after_input_id' => PayloadSchema::NULLABLE_ID,
            'last_input_id' => PayloadSchema::ID,
            'pending_tools' => PayloadSchema::listOf(self::tool()),
            'customer_notified' => ['type' => 'boolean'],
        ], [
            'topic_kind' => PayloadSchema::names(...self::TOPICS),
            ...self::REQUEST,
            self::DISCOUNT_OPTIONS => PayloadSchema::listOf(self::discountOption()),
            PaymentChoices::FIELD => PaymentChoices::shape(),
            'done_writes' => PayloadSchema::listOf(PayloadSchema::TEXT),
            'waiting_cards' => PayloadSchema::listOf(PayloadSchema::ID),
        ]);
    }

    /**
     * Volba s částkou v seznamu `discount_options`.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function discountOption(): array
    {
        return PayloadSchema::object([
            'payable' => ['type' => 'integer'],
            'currency' => PayloadSchema::TEXT,
            'tax_note' => PayloadSchema::TEXT,
        ], [
            'discount_bp' => ['type' => 'integer', 'minimum' => 0, 'maximum' => self::MAX_DISCOUNT_BP],
            'discount_amount' => ['type' => 'integer', 'minimum' => 1],
        ]);
    }

    /**
     * Pole {@see self::REQUEST}, když je obsah nese.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws Rejection
     */
    public static function validateRequest(array $payload, string $code): void
    {
        $requested = array_filter(Discounts::fields(Discounts::REQUESTED), fn (string $field): bool => isset($payload[$field]));
        if ($requested !== [] && Discounts::of($payload, Discounts::REQUESTED) === null) {
            throw QuoteNotSaved::because($code, 'Sleva je buď celé číslo v setinách procenta od 1 do 10000, nebo kladná částka v haléřích.');
        }
        foreach (['quote_id', 'quote_revision_id'] as $field) {
            if (array_key_exists($field, $payload)) {
                PayloadFields::id($payload, $field, $code, nullable: true);
            }
        }
    }

    /**
     * Obsah pro model se slevou, kterou zákazník chce, slovy (`requested_discount`: „10 %“, „500 Kč“; `null` = neřekl kolik).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function spokenDiscount(array $payload): array
    {
        $rest = array_diff_key($payload, array_flip(Discounts::fields(Discounts::REQUESTED)));

        return count($rest) === count($payload) ? $payload : [...$rest, 'requested_discount' => Discounts::of($payload, Discounts::REQUESTED)?->spoken()];
    }

    /**
     * Čekající volání nástroje v seznamu `pending_tools`.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function tool(): array
    {
        return PayloadSchema::object(['reply_seq' => PayloadSchema::COUNT, 'tool_index' => PayloadSchema::COUNT, 'tool_name' => PayloadSchema::TEXT]);
    }

    /**
     * @throws Rejection
     */
    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        $reason = PayloadFields::text($payload, 'reason', $code);
        PayloadFields::id($payload, 'after_input_id', $code, nullable: true);
        PayloadFields::id($payload, 'last_input_id', $code);
        PayloadFields::flag($payload, 'customer_notified', $code);
        $this->validateTopic($payload, $code);
        $tools = $payload['pending_tools'];

        if (preg_match('/'.Named::PATTERN.'/', $reason) !== 1 || ! is_array($tools) || ! array_is_list($tools)) {
            throw new Rejection($code, 'Kód důvodu je jméno modulu a čekající nástroje seznam.');
        }
        foreach ($tools as $tool) {
            /** @var array<string, mixed> $tool */
            $tool = is_array($tool) ? $tool : [];
            PayloadSchema::only($tool, self::tool(), $code);
            PayloadFields::count($tool, 'reply_seq', $code);
            PayloadFields::count($tool, 'tool_index', $code);
            PayloadFields::text($tool, 'tool_name', $code);
        }
    }

    /**
     * Pole tématu, když je předání nese.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws Rejection
     */
    private function validateTopic(array $payload, string $code): void
    {
        if (array_key_exists('topic_kind', $payload)) {
            PayloadFields::oneOf($payload, 'topic_kind', self::TOPICS, $code);
        }
        foreach (['done_writes', 'waiting_cards'] as $field) {
            if (array_key_exists($field, $payload)) {
                $items = PayloadFields::texts($payload, $field, $code, distinct: $field !== 'done_writes');
                if ($field === 'waiting_cards') {
                    array_walk($items, fn (string $id) => PayloadFields::id(['id' => $id], 'id', $code));
                }
            }
        }
        PaymentChoices::validate($payload, $code);
        self::validateRequest($payload, $code);
        $options = $payload[self::DISCOUNT_OPTIONS] ?? [];
        if (! is_array($options) || ! array_is_list($options)) {
            throw new Rejection($code, 'Volby slevy jsou seznam.');
        }
        foreach ($options as $option) {
            /** @var array<string, mixed> $option */
            $option = is_array($option) ? $option : [];
            PayloadSchema::only($option, self::discountOption(), $code);
            $payable = $option['payable'];
            PayloadFields::text($option, 'currency', $code);
            if ((! self::withoutDiscount($option) && Discounts::of($option) === null) || ! is_int($payable) || ! is_string($option['tax_note'])) {
                throw QuoteNotSaved::because($code, 'Volba slevy má slevu od 0 do 10000 setin procenta nebo kladnou částku, celočíselnou částku po slevě a poznámku k dani.');
            }
        }
    }

    /**
     * Volba „Bez slevy“.
     *
     * @param  array<string, mixed>  $option
     */
    private static function withoutDiscount(array $option): bool
    {
        return array_intersect_key($option, array_flip(Discounts::fields())) === Discounts::NONE;
    }

    /**
     * Volby s částkou slovy, jak je řemeslník uvidí a jak je Bára uslyší jako jeho odpověď: „Po slevě 10 %:
     * 6 300 Kč s DPH“, „Bez slevy: 7 000 Kč“. Poznámka k dani jde s částkou, aby ji Bára zákazníkovi neubrala.
     * Volby platby ({@see PaymentChoices}) jdou za nimi. Bez voleb jen vlastní slova.
     */
    public function options(array $payload): array
    {
        return [...$this->discountLabels($payload), ...PaymentChoices::options($payload)];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function discountLabels(array $payload): array
    {
        /** @var list<array{discount_bp?: int, discount_amount?: int, payable: int, currency: string, tax_note: string}> $options validate() hlídá tvar */
        $options = $payload[self::DISCOUNT_OPTIONS] ?? [];

        return array_map(fn (array $option): string => self::labelled(Discounts::of($option))
            .': '.SpokenAmount::of($option['payable'], $option['currency']).($option['tax_note'] === '' ? '' : ' '.$option['tax_note']), $options);
    }

    private static function labelled(?Discount $discount): string
    {
        return $discount === null ? 'Bez slevy' : 'Po slevě '.$discount->spoken();
    }

    /**
     * Volby slevy jako texty možností ({@see self::discountLabels()}), sleva, kterou zákazník chce
     * ({@see self::spokenDiscount()}), a zbytek faktury v korunách ({@see PaymentChoices::forModel()}).
     */
    public function payloadForModel(array $payload): array
    {
        $shown = self::spokenDiscount(PaymentChoices::forModel($payload));
        if (array_key_exists(self::DISCOUNT_OPTIONS, $payload)) {
            $shown[self::DISCOUNT_OPTIONS] = $this->discountLabels($payload);
        }

        return $shown;
    }

    /**
     * Vybraná volba je odpověď, kterou chce zákazník slyšet: Bára mu ji předá sama, stejně jako tlačítko u otázky
     * z `ask_tradesman` (#810), a slevu pošle přes kartu (`relayed_discount`). Vlastní slova u předání zůstávají
     * na rozhovoru s řemeslníkem (#616). Volba platby je rozhodnutí pro Báru, zákazníkovi se nepředává (#1522).
     */
    public function relaysAnswer(array $answer): bool
    {
        return is_string($answer['option'] ?? null) && ! PaymentChoices::chosen($answer);
    }

    public function answerWakesThinking(array $payload, array $answer): bool
    {
        return PaymentChoices::wakesThinking($payload, $answer);
    }

    /**
     * Volba platby má výklad svůj ({@see PaymentChoices::meaning()}). Volba slevy se vykládá sama textem, který jí dal kód
     * ({@see self::discountLabels()}): předání znění nemá, takže bez ní tah o kartě věděl jen „zodpovězeno“ a řemeslníkovi,
     * který slevu odklikl, Bára řekla, že neodpověděl (#1819, živé přehrání PR #2361).
     */
    public function choiceMeaning(array $payload, array $answer, ?array $done): ?string
    {
        $option = $answer['option'] ?? null;

        return is_string($option) && in_array($option, $this->discountLabels($payload), true) ? $option : PaymentChoices::meaning($payload, $answer, $done);
    }

    /** Kartu s volbami platby vyřídí věta jako ťuknutí: volbu vybere Bára podle jeho slov (#1522, „nebo věta“). */
    public function answeredBySentence(array $payload): bool
    {
        return PaymentChoices::options($payload) !== [];
    }

    /** Znění pro model u odpovědi větou: co znamenají volby platby; jiné předání znění nemá. */
    public function relayedQuestion(array $payload): ?string
    {
        return PaymentChoices::question($payload);
    }

    /**
     * Ťuknutí na volbu se slevou připraví novou verzi nabídky s touto slevou a kartu „Poslat?“ (`discount_quote`, #1537;
     * zakladatel 25. 11. 2026: „Nová verze a karta (Doporučeno)“). Volba se pozná podle textu, který jí dal kód
     * ({@see self::options()}), ne podle jazyka. Bez slevy, vlastní slova nebo předání bez verze nabídky příkaz nemá:
     * nabídka se nemění. Slevu se zapsanou verzí zákazník dostane nabídkou z karty „Poslat?“, kterou příkaz založil, a jinou
     * zprávu o ní ne: jedna odpověď, jeden odesílatel (`RelayedAnswers::sentByCard()`, #1819; volba agenta v PR #2361,
     * čeká na schválení zakladatele).
     * Volba platby má příkaz svůj ({@see PaymentChoices::command()}).
     */
    public function command(array $payload, array $answer): ?CommandCall
    {
        $index = array_search($answer['option'] ?? null, $this->discountLabels($payload), true);
        /** @var list<array{discount_bp?: int, discount_amount?: int, payable: int, currency: string, tax_note: string}> $options validate() hlídá tvar */
        $options = $payload[self::DISCOUNT_OPTIONS] ?? [];
        $option = is_int($index) ? $options[$index] : null;
        $quote = $payload['quote_id'] ?? null;
        $revision = $payload['quote_revision_id'] ?? null;
        $discount = $option === null ? null : Discounts::of($option);
        if ($option === null || $discount === null || ! is_string($quote) || ! is_string($revision)) {
            return PaymentChoices::command($payload, $answer);
        }

        return new CommandCall(DiscountQuoteCommand::NAME, ['quote_id' => $quote, 'quote_revision_id' => $revision, ...Discounts::data($discount), 'payable' => $option['payable']]);
    }

    /**
     * Předání, které Bára dala sama tvrzením `handoff` (nese `topic_kind`, #629), nahradí upřesnění
     * zákazníka jako textová otázka: řemeslník uvidí upřesněné znění místo starého, stejně jako
     * u `ask_tradesman` (zakladatel 16. 11. 2026, #221: „Ano, jako textová otázka (Recommended)“).
     * Záloha tahu téma nemá a nese čekající nástroje, co se mělo stát; ta stojí dál vedle nové otázky.
     *
     * TODO(#712): nástupce je textová otázka, takže karta po nahrazení neukáže téma, slevu
     * (`requested_discount_bp`) ani rozsah zpráv jako pole, jen ve větě Báry.
     */
    public function supersedable(array $payload): bool
    {
        return array_key_exists('topic_kind', $payload);
    }

    /**
     * Bára pozná odpověď v rozhovoru a předání sama zavře (zakladatel 7. 11. 2026, #616). Karta s volbami se místo
     * toho vyřizuje jako ťuknutím ({@see self::answeredBySentence()}): zavření by volbu neprovedlo.
     */
    public function closesInConversation(array $payload): bool
    {
        return ! $this->answeredBySentence($payload);
    }

    /**
     * Konec rozsahu vstupů: `last_input_id` je včetně a poslední vstup tahu, takže je to poslední
     * zpráva z rozsahu; `after_input_id` je jen jeho začátek.
     */
    public function customerInputId(array $payload): string
    {
        /** @var string validate() hlídá UUID */
        return $payload['last_input_id'];
    }
}
