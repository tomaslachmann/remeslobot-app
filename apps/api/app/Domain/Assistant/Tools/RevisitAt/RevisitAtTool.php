<?php

namespace App\Domain\Assistant\Tools\RevisitAt;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecidesTurn;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionReason;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Support\Time\IsoTimeRange;

/**
 * Hlídač se k věci vrátí později (CONTEXT: Rozhodnutí; #1092, ADR 0044): `revisit_at(when, reason)`
 * zapíše rozhodnutí `revisit` a založí podnět `revisit` s časem `when`, nad subjektem tahu. Kdy se
 * vrátit, posoudí Bára; kód čte jen strukturovaný čas ({@see IsoTimeRange::instant()}), nikdy slova.
 * Čas musí být od `assistant.revisit.min_minutes` do `assistant.revisit.max_days` od teď (rozhodnutí
 * orchestrátora 15. 11. 2026): bližší by tah zacyklil, vzdálenější by podnět nechal viset. Subjekt je
 * vždy ten tahu a akce navíc ověří, že patří téže firmě ({@see RecordDecision}).
 */
final readonly class RevisitAtTool implements TurnTool
{
    use DecidesTurn;

    public const string NAME = 'revisit_at';

    private const string DESCRIPTION = 'Zavolej, když se teď nikomu ozývat nemáš, ale má smysl se k věci vrátit později '
        .'(čekáš na odpověď, termín ještě nepřišel, řemeslník je zítra v práci). Nikomu nic nepošleš a tím končíš. V zadaný čas dostaneš podnět a znovu se zamyslíš.';

    public const string RECORDED = 'Zapsáno, k věci se v zadaný čas vrátíš. Nic dalšího nedělej.';

    public const string BAD_TIME = 'Čas „when“ nejde přečíst. Pošli budoucí okamžik ve formátu ISO 8601 s posunem pásma firmy (například 2026-11-10T09:00:00+01:00).';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'when' => ['type' => 'string', 'description' => 'Kdy se k věci vrátit: okamžik v ISO 8601 s posunem pásma firmy, například 2026-11-10T09:00:00+01:00. Nejdřív za '.self::minMinutes().' minut, nejpozději za '.self::maxDays().' dní od teď.'],
            'reason' => DecisionReason::schemaProperty(),
        ]), StrictSchema::JSON_FLAGS));
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Obnova vezme uložený výsledek dřív, než čas znovu posoudí: mezitím mohl uplynout.
        return $this->earlier($run) ?? $this->revisit($call, $run);
    }

    private function revisit(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $when = IsoTimeRange::instant($call->input['when'] ?? null);
        if ($when === null) {
            return ToolOutcome::error(self::BAD_TIME);
        }
        if ($when < now()->addMinutes(self::minMinutes())) {
            return ToolOutcome::error('Čas „when“ je příliš brzy nebo už byl. Vrať se nejdřív za '.self::minMinutes().' minut od teď; k tomu, co se děje hned, se nevracej, jen o tom rozhodni teď.');
        }
        if ($when > now()->addDays(self::maxDays())) {
            return ToolOutcome::error('Čas „when“ je příliš daleko. Vrať se nejpozději za '.self::maxDays().' dní od teď; na později se zatím nevracej, mlč přes stay_silent.');
        }

        return $this->decide($call, $run, DecisionKind::Revisit, $when);
    }

    private function recorded(): string
    {
        return self::RECORDED;
    }

    private static function minMinutes(): int
    {
        return config()->integer('assistant.revisit.min_minutes');
    }

    private static function maxDays(): int
    {
        return config()->integer('assistant.revisit.max_days');
    }
}
