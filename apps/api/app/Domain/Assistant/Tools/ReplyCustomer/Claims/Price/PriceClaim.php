<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Script\ScriptPrice;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Units\Quantity\Quantity;

/**
 * Tvrzení `price` (návrh §2.2, #625): cena položky z potvrzeného ceníku ve scénáři. Částku do textu
 * doplní kód: bez množství sazbu „od 350 Kč/m²“ ({@see ScriptPrice::rate()}), s množstvím orientační
 * rozpětí „orientačně 4–5 tisíc“ ({@see ScriptPrice::estimate()}), bez „za práci“ (zakladatel
 * 7. 11. 2026: „Bez „za práci“ (Recommended)“). Model částku nepíše.
 *
 * Třída rizika „na potvrzení, dokud řemeslník oblast nepovolí“: bez povolení jde odpověď na návrh,
 * s povolením odejde sama a řemeslník dostane zprávu (zakladatel 7. 11. 2026: „Bez ceny a termínu
 * sama (Recommended)“). Položka mimo scénář (nepotvrzená, cizí, vymyšlená) oporu nedá a zákazník ji
 * neuslyší ani s povolením (zakladatel 7. 11. 2026: „Nikdy, kritérium přepsat (Recommended)“): tah
 * skončí předáním hned, bez dalšího pokusu (rozhodnutí manažera k #625). Totéž platí pro množství,
 * ze kterého částka nevyjde (nula, záporné, mimo rozsah): odhad bez částky zákazník nedostane.
 */
final readonly class PriceClaim implements ClaimKind, ConfirmUntilGranted
{
    public const string NAME = 'price';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            'price_item_id' => ['type' => 'string', 'description' => 'id položky ze scénáře (prices). Do textu dej {claim:n}, částka se doplní sama; sám ji nepiš.'],
            'quantity' => [
                'type' => ['number', 'null'],
                'description' => 'Kolik toho zákazník chce, v jednotce položky (unit), třeba 12 pro 12 m². Bez množství null: doplní se sazba „od“.',
            ],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $price = $this->price($claim, $script);
        $quantity = self::quantity($claim);

        if ($price === null || ($quantity === null ? $price->rate() : $price->estimate($quantity)) === null) {
            return null;
        }

        return [...$price->data(), 'quantity' => $quantity];
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $price = $this->price($claim, $script);
        $quantity = self::quantity($claim);

        return $quantity === null ? $price?->rate() : $price?->estimate($quantity);
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function endsTurnWithoutSupport(): bool
    {
        return true;
    }

    /** @param  array<string, mixed>  $claim */
    private function price(array $claim, ScriptContent $script): ?ScriptPrice
    {
        $id = $claim['price_item_id'] ?? null;

        return is_string($id) ? $script->price($id) : null;
    }

    /**
     * Množství jako desetinný řetězec pro výpočet (tři desetinná místa jako sloupec `numeric(12,3)`);
     * `null` = bez množství. Je to číslo ze strict schématu, ne text zákazníka.
     *
     * @param  array<string, mixed>  $claim
     */
    private static function quantity(array $claim): ?string
    {
        $quantity = $claim['quantity'] ?? null;

        if (! is_int($quantity) && ! is_float($quantity)) {
            return null;
        }

        return (new Quantity($quantity))->decimal();
    }
}
