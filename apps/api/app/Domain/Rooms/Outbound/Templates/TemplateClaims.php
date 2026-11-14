<?php

namespace App\Domain\Rooms\Outbound\Templates;

use LogicException;

/**
 * Tvrzení jedné vykreslené šablony, nejvýš jedno od každého typu. Šablona si své tvrzení vezme
 * podle typu ({@see get()}); že má přesně ta, která vyžaduje, ověřil {@see MessageTemplates::render()}.
 */
final readonly class TemplateClaims
{
    /** @var array<class-string<TemplateClaim>, TemplateClaim> */
    private array $byType;

    public function __construct(TemplateClaim ...$claims)
    {
        $byType = [];

        foreach ($claims as $claim) {
            if (isset($byType[$claim::class])) {
                throw new LogicException('Šablona zprávy dostala dvě tvrzení typu '.$claim::class.'.');
            }
            $byType[$claim::class] = $claim;
        }
        $this->byType = $byType;
    }

    /**
     * @template T of TemplateClaim
     *
     * @param  class-string<T>  $type
     * @return T
     */
    public function get(string $type): TemplateClaim
    {
        $claim = $this->byType[$type] ?? null;

        return $claim instanceof $type ? $claim : throw new LogicException("Šablona zprávy čte tvrzení {$type}, které nevyžaduje.");
    }

    /**
     * Typy tvrzení v abecedním pořadí.
     *
     * @return list<class-string<TemplateClaim>>
     */
    public function types(): array
    {
        $types = array_keys($this->byType);
        sort($types);

        return $types;
    }
}
