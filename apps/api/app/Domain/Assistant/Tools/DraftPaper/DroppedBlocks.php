<?php

namespace App\Domain\Assistant\Tools\DraftPaper;

use App\Domain\Actions\Result;
use App\Domain\Assistant\Tools\ProposeInvoice\ReplacedLines;
use App\Domain\Papers\PaperVersion;
use App\Support\Json\CanonicalJson;

/**
 * Bloky, které měla předchozí verze dokumentu a nová je nemá (#2286, review #2312 S1). Seznam bloků nahrazuje celý
 * dokument, takže když Bára na „přepiš druhý odstavec“ pošle jen ten jeden, zbytek zmizí; výčet jí řekne co, ať to
 * vrátí, nebo řekne řemeslníkovi. Stejný vzor jako {@see ReplacedLines} u nabídky a faktury; ta páruje peněžní položky
 * podle názvu, blok má stálé `id`, takže se porovná jen to. Čte uložené verze, proto obnovený tah řekne totéž.
 */
final class DroppedBlocks
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SAID = ' Dokument měl i bloky, které v novém seznamu nejsou, a ty z něj zmizely: %s. Seznam bloků nahrazuje celý dokument; jestli je řemeslník odebrat nechtěl, pošli draft_paper znovu se všemi bloky v pořadí a tyhle přidej bez id, jinak mu řekni, co z dokumentu zmizelo.';

    /** Věta o zmizelých blocích i s jejich obsahem po úpravě `$edited`, nebo prázdný text. */
    public static function sentence(Result $edited): string
    {
        $number = $edited->data['number'] ?? null;
        $paperId = $edited->data['paper_id'] ?? null;
        if (! is_int($number) || ! is_string($paperId)) {
            return '';
        }
        $versions = PaperVersion::query()->where('paper_id', $paperId)->whereIn('number', [$number - 1, $number])->get()->keyBy('number');
        $kept = array_column($versions->get($number)->content ?? [], 'id');
        $dropped = array_filter($versions->get($number - 1)->content ?? [], fn (array $block): bool => ! in_array($block['id'], $kept, true));

        return $dropped === [] ? '' : sprintf(self::SAID, implode('; ', array_map(
            fn (array $block): string => CanonicalJson::encode(['type' => $block['type'], 'slots' => $block['slots']]),
            $dropped,
        )));
    }
}
