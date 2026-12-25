<?php

namespace App\Domain\Assistant\ClaimChecks\Reads;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\Internal\RestoredTurn;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKinds;
use JsonException;

/**
 * Přečetl tah záznam s penězi (#850, poznámka z review #958)? Záznam druhu, který nese peníze ({@see RecordKinds::carriesMoney()}:
 * faktura, náklad, platba, dobropis), nese částky, které může Bára zopakovat i bez `get_total`; taková věta jde přes
 * kontrolu částek stejně jako po součtu. Tah, jehož uložený krok nejde obnovit, kontrolou projde taky: raději kontrola
 * navíc než bez ní (stejně jako rozhovor, review #2092 L5). Tah, který model ještě nevolal, nic nepřečetl. Rozhoduje, co v tahu nástroje doopravdy vrátily: adresy záznamů ve výsledcích volání, která v tomto tahu
 * skončila bez chyby ({@see RestoredTurn::succeeded()}), ne číslice v textu (ADR 0041). Adresa záznamu je strukturovaný
 * identifikátor `druh/uuid`; jiný text pod klíčem `address` (adresa místa) se přeskočí. Paměť nástrojů z dřívějších
 * tahů tu není: tu hlídá kanál sám (`ToolMemoryBlock`).
 */
final readonly class MeasuredReads
{
    private const string ADDRESS = 'address';

    public function __construct(private RecordKinds $kinds) {}

    public function in(RestoredTurn $restored): bool
    {
        if ($restored->prompt() === null) {
            return $restored->steps()->lastReply() !== null;
        }

        return $this->money($this->addresses($restored));
    }

    /**
     * Adresy záznamů, které tahu vrátily nástroje, i vnořené v řádcích výpisu.
     *
     * @return list<RecordAddress>
     */
    public function addresses(RestoredTurn $restored): array
    {
        return array_merge([], ...array_map(fn (array $pair): array => self::addressesIn($pair[1]), $restored->succeeded()));
    }

    /** @param  list<RecordAddress>  $addresses */
    public function money(array $addresses): bool
    {
        return array_any($addresses, fn (RecordAddress $address): bool => $this->kinds->carriesMoney($address->kind));
    }

    /**
     * Vědomá mez: výsledek, ke kterému nástroj sám připojil větu za JSON (`draft_quote`, `remember`…), se tu nepřečte.
     * Žádný takový dnes adresu záznamu s penězi nevrací. Nástroj, který ji vracet začne, musí vrátit čistý JSON, jinak
     * se kvůli němu kontrola částek nespustí.
     *
     * @return list<RecordAddress>
     */
    private static function addressesIn(ToolResult $result): array
    {
        try {
            $decoded = json_decode($result->content, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }
        if (! is_array($decoded)) {
            return [];
        }
        $addresses = [];
        array_walk_recursive($decoded, function (mixed $value, int|string $key) use (&$addresses): void {
            $address = $key === self::ADDRESS && is_string($value) ? self::address($value) : null;
            if ($address !== null) {
                $addresses[] = $address;
            }
        });

        return $addresses;
    }

    private static function address(string $value): ?RecordAddress
    {
        try {
            return RecordAddress::parse($value);
        } catch (Rejection) {
            return null;
        }
    }
}
