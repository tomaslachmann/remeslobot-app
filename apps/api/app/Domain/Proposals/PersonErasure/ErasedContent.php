<?php

namespace App\Domain\Proposals\PersonErasure;

use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;
use Illuminate\Support\Str;

/**
 * Obsah a odpověď návrhu po výmazu člověka (#296 díl C, ADR 0040): tvar zůstane, každý text zmizí. Text kód nečte
 * (ADR 0041), takže neumí odstranit jen jméno: vyprázdní každý řetězec, který není strukturovaný údaj. Zůstanou ID
 * (UUID), datum a čas v ISO tvaru, hodnoty výčtů ze schématu druhu návrhu (`kind`, stav) a jména odložených příkazů;
 * čísla a pravdivostní hodnoty se nemění. Kdo starou kartu čte, najde stejná pole, jen bez slov.
 */
final readonly class ErasedContent
{
    /** Datum nebo datum s časem v ISO 8601, jak ho obsah karet nese (termíny, splatnost). */
    private const string ISO_DATE = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/';

    public function __construct(private ProposalTypes $types, private DeferredCommands $commands) {}

    /**
     * @param  array<string, mixed>  $content  obsah nebo odpověď návrhu `$proposal`
     * @return array<string, mixed>
     */
    public function of(Proposal $proposal, array $content): array
    {
        /** @var array<string, mixed> */
        return self::without($content, [...$this->commands->names(), ...$this->enums($proposal)]);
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
