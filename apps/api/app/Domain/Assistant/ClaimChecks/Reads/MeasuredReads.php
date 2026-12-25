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
        foreach ($restored->succeeded() as [, $result]) {
            if ($this->carriesMoney($result)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Vědomá mez: výsledek, ke kterému nástroj sám připojil větu za JSON (`draft_quote`, `remember`…), se tu nepřečte.
     * Žádný takový dnes adresu záznamu s penězi nevrací. Nástroj, který ji vracet začne, musí vrátit čistý JSON, jinak
     * se kvůli němu kontrola částek nespustí.
     */
    private function carriesMoney(ToolResult $result): bool
    {
        try {
            $decoded = json_decode($result->content, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }
        if (! is_array($decoded)) {
            return false;
        }
        $money = false;
        array_walk_recursive($decoded, function (mixed $value, int|string $key) use (&$money): void {
            $money = $money || ($key === self::ADDRESS && is_string($value) && $this->moneyAddress($value));
        });

        return $money;
    }

    private function moneyAddress(string $address): bool
    {
        try {
            return $this->kinds->carriesMoney(RecordAddress::parse($address)->kind);
        } catch (Rejection) {
            return false;
        }
    }
}
