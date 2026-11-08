<?php

namespace App\Domain\Evals\Kinds\LabelledJudge;

use App\Domain\Evals\Cases\LabelledSet;
use App\Domain\Evals\Kinds\LabelledJudge\Judges\OldJudges;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use InvalidArgumentException;
use JsonException;

/**
 * Běh B (#568): položky ručně označené sady jako případy `evals:run --labelled-set=…`. Oba staří
 * soudci dostanou přesně tytéž položky jako Sol (`src/labelled/labelledSet.ts`): stejnou odpověď,
 * stejná data pro soudce, po jednom tvrzení. Sada se ověří celá dřív, než se zavolá model.
 *
 * TODO(#569): po přepnutí na promptfoo se smaže i s volbou `--labelled-set` a vstupem `old_judge_set`.
 */
final readonly class LabelledSetCases implements LabelledSet
{
    public function __construct(private OldJudges $judges, private TurnWorlds $worlds) {}

    /**
     * @return list<LabelledJudgeCase>
     *
     * @throws InvalidArgumentException když sada nejde přečíst, má neznámý druh, vadnou položku nebo dvě stejná id
     */
    public function load(string $path): array
    {
        try {
            $set = json_decode(is_file($path) ? (string) file_get_contents($path) : '', true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException("{$path}: označená sada nejde přečíst ({$e->getMessage()}).", previous: $e);
        }
        if (! is_array($set) || ($set['format_version'] ?? null) !== 1 || ! is_array($set['items'] ?? null) || $set['items'] === []) {
            throw new InvalidArgumentException("{$path}: označená sada nemá format_version 1 a neprázdné items.");
        }
        try {
            $cases = array_map(function (mixed $raw): LabelledJudgeCase {
                $item = LabelledItem::from($raw);
                try {
                    return new LabelledJudgeCase($item, $this->judges->get($item->kind)->prepare($item), $this->worlds);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException("položka {$item->id}: {$e->getMessage()}", previous: $e);
                }
            }, array_values($set['items']));
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("{$path}: {$e->getMessage()}", previous: $e);
        }
        $ids = array_map(fn (LabelledJudgeCase $case) => $case->id(), $cases);

        return count($ids) === count(array_unique($ids)) ? $cases : throw new InvalidArgumentException("{$path}: dvě položky mají stejné id.");
    }
}
