<?php

namespace App\Domain\Proposals\PersonErasure;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\ProposalTypes;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Obsah a odpověď návrhu po výmazu člověka (#296 díl C, ADR 0040): tvar zůstane, každý text zmizí. Text kód nečte
 * (ADR 0041), takže neumí odstranit jen jméno: vyprázdní každý řetězec, který není strukturovaný údaj. Zůstanou ID
 * (UUID), datum a čas v ISO tvaru, hodnoty výčtů ze schématu druhu návrhu (`kind`, stav) a jména odložených příkazů;
 * čísla a pravdivostní hodnoty se nemění. Kdo starou kartu čte, najde stejná pole, jen bez slov. V odpovědi navíc zůstane
 * rozhodnutí ({@see self::answer()}).
 */
final readonly class ErasedContent
{
    /** Datum nebo datum s časem v ISO 8601, jak ho obsah karet nese (termíny, splatnost). */
    private const string ISO_DATE = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/';

    public function __construct(private ProposalTypes $types, private DeferredCommands $commands) {}

    /**
     * Obsah návrhu bez textu.
     *
     * @return array<string, mixed>
     */
    public function payload(Proposal $proposal): array
    {
        /** @var array<string, mixed> */
        return self::without($proposal->payload, $this->names($proposal));
    }

    /**
     * Odpověď návrhu bez slov řemeslníka. Rozhodnutí zůstane (`approve`, `decline`, volba z pevné nabídky): říká, jak
     * karta dopadla, a u podepsané karty je součástí podepsané zprávy. Je to hodnota, kterou druh návrhu sám nabízí
     * ({@see ProposalType::answerOptions()}) a která není textem z obsahu karty; možnost otázky, kterou napsal parťák
     * („v pátek“), text je a zmizí.
     *
     * @return array<string, mixed>|null
     */
    public function answer(Proposal $proposal): ?array
    {
        if ($proposal->answer === null) {
            return null;
        }
        $offered = array_diff($this->offered($proposal), self::strings($proposal->payload));

        /** @var array<string, mixed> */
        return self::without($proposal->answer, [...$this->names($proposal), ...$offered]);
    }

    /**
     * Důvod stažení bez textu: jeho údaje nesou třeba název položky nebo číslo dokladu.
     *
     * @return array<string, mixed>|null
     */
    public function withdrawal(Proposal $proposal): ?array
    {
        /** @var array<string, mixed>|null */
        return $proposal->withdrawal === null ? null : self::without($proposal->withdrawal, $this->names($proposal));
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @param  list<string>  $names
     * @return array<array-key, mixed>
     */
    private static function without(array $content, array $names): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_array($value) => self::without($value, $names),
            is_string($value) => Str::isUuid($value) || preg_match(self::ISO_DATE, $value) === 1 || in_array($value, $names, true) ? $value : '',
            default => $value,
        }, $content);
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @return list<string>
     */
    private static function strings(array $content): array
    {
        return array_values(array_filter(Arr::flatten($content), is_string(...)));
    }

    /**
     * Jména, která text nejsou: odložené příkazy a hodnoty výčtů ze schématu obsahu druhu návrhu.
     *
     * @return list<string>
     */
    private function names(Proposal $proposal): array
    {
        return [...$this->commands->names(), ...$this->enums($proposal)];
    }

    /**
     * Hodnoty odpovědí, které druh návrhu ke kartě nabízí; karta, kterou druh už neumí přečíst, žádné nemá.
     *
     * @return list<string>
     */
    private function offered(Proposal $proposal): array
    {
        try {
            return self::strings($this->types->find($proposal->type)?->answerOptions($proposal)->choices ?? []);
        } catch (Rejection|ModelNotFoundException) {
            return [];
        }
    }

    /**
     * Hodnoty výčtů (`enum`, `const`) ze schématu obsahu druhu návrhu; druh, který registr už nezná, žádné nemá.
     *
     * @return list<string>
     */
    private function enums(Proposal $proposal): array
    {
        $type = $this->types->find($proposal->type);
        if ($type === null) {
            return [];
        }
        $names = [];
        $schema = (array) json_decode($type->payloadSchema('{"type":"object"}'), true, flags: JSON_THROW_ON_ERROR);
        array_walk_recursive($schema, function (mixed $value, int|string $key) use (&$names): void {
            // Hodnoty `enum` jsou v poli pod číselnými klíči, `const` je hodnota sama; jiný řetězec ve schématu je klíčové slovo.
            if (is_string($value) && (is_int($key) || $key === 'const')) {
                $names[] = $value;
            }
        });

        return $names;
    }
}
