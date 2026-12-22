<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Internal\JsonObject;
use App\Domain\Ai\Internal\Schemas\SchemaCounts;

/**
 * Rozpočet strict schémat jednoho requestu (H5, návrh §1.7) v průniku poskytovatelů. Anthropic
 * dovolí v requestu nejvýš 20 strict nástrojů, 24 volitelných a 16 union parametrů napříč strict
 * schématy; OpenAI strict chce všechny vlastnosti v `required` a volitelnost jen jako union s `null`.
 * V průniku tedy žádný volitelný parametr, nullable pole je union a zbytek limitu je rezerva.
 *
 * Navíc strop gramatiky Anthropic: request, jehož strict schémata se zkompilují do moc velké gramatiky, odmítne
 * s HTTP 400 (limit nezveřejňuje). Hlídá ho odhad velikosti ({@see self::MAX_SCHEMA_SIZE}); klíčová slova, která odhad
 * nezná, strict schéma mít nesmí (oprava #1073, review #1389 L4).
 *
 * Počítají se strict nástroje a schéma odpovědi; nestrict nástroje do rozpočtu nepatří. Jak se
 * parametry počítají, říká {@see SchemaCounts}.
 */
final readonly class SchemaBudget
{
    public const int MAX_STRICT_TOOLS = 12;

    public const int MAX_OPTIONAL_PARAMETERS = 0;

    public const int MAX_UNION_PARAMETERS = 10;

    /**
     * Výchozí strop velikosti strict schémat pro katalog a vynucenou odpověď tahu. Odhad počítá podschémata,
     * hodnoty výčtů a typy navíc ({@see SchemaCounts}).
     * Kalibrační bod stropu je režim customer se sdílenou větví tvrzení včetně `invoice` (#1919), velikost 82:
     * živě ověřeno 11. 12. 2026 (PR #1923). Předchozí bod, velikost 81, prošel živým voláním na Haiku
     * 24. 11. 2026 (PR #1468). U původního tvaru 22. 11. 2026 prošla velikost 99, s další větví
     * `anyOf` v `reply_customer` Anthropic velikost 103 odmítl s HTTP 400 „The compiled grammar is too large“
     * (oprava #1073). Anthropic svůj limit nezveřejňuje. Každé zvýšení stropu musí projít živým voláním
     * zákaznického tahu (#104). 84 = režim customer s polem `channel` v `reply_customer` (#1593),
     * zákaznický tah s ním prošel živým voláním 12. 12. 2026 (PR #1949). 86 = navíc pole `waiting_reply_stands` (#1990),
     * zákaznický tah s ním prošel živým voláním 16. 12. 2026 (PR #2041). 87 = navíc druh tvrzení `invoice_lines` ve
     * sdílené větvi (#635); živé volání zákaznického tahu je podmínkou sloučení PR #2099. 88 = navíc téma `payment`
     * ve výčtu `topic_kind` tvrzení `handoff` (#1522); živé volání zákaznického tahu je podmínkou sloučení PR #2218.
     */
    public const int MAX_SCHEMA_SIZE = 88;

    /** Klíčová slova mimo odhad velikosti ({@see SchemaCounts::UNESTIMATED}) strict schéma nemá. */
    public const int MAX_UNESTIMATED_KEYWORDS = 0;

    private function __construct(
        public int $strictTools,
        public int $optionalParameters,
        public int $unionParameters,
        public int $schemaSize,
        public int $unestimatedKeywords,
    ) {}

    /**
     * @param  list<Tool>  $tools
     */
    public static function of(array $tools, ?OutputSchema $outputSchema = null): self
    {
        $strict = Tool::onlyStrict($tools);
        $schemas = array_map(fn (Tool $tool) => JsonObject::decode($tool->parametersSchema, 'Schéma parametrů nástroje'), $strict);

        if ($outputSchema !== null) {
            $schemas[] = JsonObject::decode($outputSchema->schema, 'Schéma odpovědi');
        }

        $optional = 0;
        $unions = 0;
        $size = 0;
        $unestimated = 0;

        foreach ($schemas as $schema) {
            $counts = SchemaCounts::of($schema);
            $optional += $counts['optional'];
            $unions += $counts['unions'];
            $size += $counts['size'];
            $unestimated += $counts['unestimated'];
        }

        return new self(count($strict), $optional, $unions, $size, $unestimated);
    }

    /**
     * Co rozpočet překračuje; prázdný seznam = request se vejde. Samostatný tok s vlastním
     * rozpočtem velikosti může předat jeho strop a použít stejné kontroly schématu.
     *
     * @return list<string>
     */
    public function violations(int $maxSchemaSize = self::MAX_SCHEMA_SIZE): array
    {
        $limits = [
            'strict nástrojů' => [$this->strictTools, self::MAX_STRICT_TOOLS, ''],
            'volitelných parametrů' => [$this->optionalParameters, self::MAX_OPTIONAL_PARAMETERS, ''],
            'union parametrů (nullable pole včetně)' => [$this->unionParameters, self::MAX_UNION_PARAMETERS, ''],
            'velikost strict schémat (odhad: podschémata, hodnoty výčtů a typy)' => [$this->schemaSize, $maxSchemaSize, ' (strop zvýšit jen po živém volání zákaznického tahu, zmenšit gramatiku #104)'],
            'klíčových slov mimo odhad velikosti ('.implode(', ', SchemaCounts::UNESTIMATED).')' => [$this->unestimatedKeywords, self::MAX_UNESTIMATED_KEYWORDS, ''],
        ];
        $violations = [];

        foreach ($limits as $what => [$count, $max, $note]) {
            if ($count > $max) {
                $violations[] = "{$count} {$what}, nejvýš {$max}{$note}";
            }
        }

        return $violations;
    }
}
