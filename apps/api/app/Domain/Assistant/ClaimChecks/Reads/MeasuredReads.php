<?php

namespace App\Domain\Assistant\ClaimChecks\Reads;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKinds;
use Illuminate\Contracts\Container\Container;
use JsonException;

/**
 * Přečetl tah záznam s penězi (#850, poznámka z review #958)? Záznam druhu, který nese peníze ({@see RecordKinds::carriesMoney()}:
 * faktura, náklad, platba, dobropis), nese částky, které může Bára zopakovat i bez `get_total`; taková věta jde přes
 * kontrolu částek stejně jako po součtu. Tah, jehož uložený krok nejde obnovit, kontrolou projde taky: raději kontrola
 * navíc než bez ní (stejně jako rozhovor, review #2092 L5). Tah, který model ještě nevolal, nic nepřečetl. Rozhoduje, co v tahu nástroje doopravdy vrátily: adresy záznamů ve výsledcích volání, která v tomto tahu
 * skončila bez chyby ({@see TurnRestore::succeeded()}), ne číslice v textu (ADR 0041). Adresa záznamu je strukturovaný
 * identifikátor `druh/uuid`; jiný text pod klíčem `address` (adresa místa) se přeskočí. Paměť nástrojů z dřívějších
 * tahů tu není: tu hlídá kanál sám (`ToolMemoryBlock`).
 *
 * Obnova tahu i registr druhů se berou z kontejneru až při použití: obnova stojí na registru nástrojů a nástroje
 * (`answer_search`) přes své kanály potřebují tuhle třídu (stejně jako `TotalsCheck`); registr režimů, který ji drží, je singleton.
 */
final readonly class MeasuredReads
{
    private const string ADDRESS = 'address';

    public function __construct(private Container $container) {}

    public function in(AssistantTurn $turn): bool
    {
        $restore = $this->container->make(TurnRestore::class);
        if ($restore->prompt($turn) === null) {
            return $this->container->make(TurnJournal::class)->steps($turn)->lastReply() !== null;
        }
        $kinds = $this->container->make(RecordKinds::class);
        foreach ($restore->succeeded($turn) as [, $result]) {
            if ($this->carriesMoney($result, $kinds)) {
                return true;
            }
        }

        return false;
    }

    private function carriesMoney(ToolResult $result, RecordKinds $kinds): bool
    {
        // Za výsledkem nástroje může po prázdném řádku stát, co se Báře vybavilo, a rada jádra (`ToolCalls`); výsledek
        // sám je JSON na jednom řádku.
        try {
            $decoded = json_decode(explode("\n\n", $result->content, 2)[0], true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }
        if (! is_array($decoded)) {
            return false;
        }
        $money = false;
        array_walk_recursive($decoded, function (mixed $value, int|string $key) use (&$money, $kinds): void {
            $money = $money || ($key === self::ADDRESS && is_string($value) && self::moneyAddress($value, $kinds));
        });

        return $money;
    }

    private static function moneyAddress(string $address, RecordKinds $kinds): bool
    {
        try {
            return $kinds->carriesMoney(RecordAddress::parse($address)->kind);
        } catch (Rejection) {
            return false;
        }
    }
}
