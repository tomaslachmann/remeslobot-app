<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\DrawerServiceProvider;
use App\Support\Registry\NamedRegistry;
use LogicException;
use ReflectionMethod;
use Throwable;

/**
 * Registr druhů záznamů šuplíku (pod {@see DrawerServiceProvider::RECORD_KINDS}). Obecné čtení
 * (#843) druh najde podle jména a nevětví se: schéma výpisu skládá z {@see names()}
 * a {@see RecordKind::filters()}, takže nový druh stačí zaregistrovat.
 *
 * Registr nevznikne, když některý druh nechává pevnou hranici {@see RecordKind::excluded()}
 * mlčky prázdnou: buď dotaz zužuje, nebo nese značku {@see NothingToExclude} s důvodem.
 *
 * @extends NamedRegistry<RecordKind>
 */
final class RecordKinds extends NamedRegistry
{
    /**
     * @param  iterable<mixed>  $items
     *
     * @throws LogicException druh bez vyřazování i bez značky, nebo značka, která neplatí
     */
    public function __construct(iterable $items)
    {
        parent::__construct($items);

        foreach ($this->all() as $kind) {
            self::requireExclusion($kind);
        }
    }

    /**
     * Celý záznam podle adresy, jak ji poslal model nebo mobil; `null`, když záznam není.
     *
     * @return array<string, mixed>|null
     *
     * @throws Rejection adresa nemá tvar `druh/uuid` nebo druh registr nezná (text říká povolené druhy); nic se nenačte
     */
    public function read(string $address, Actor $actor): ?array
    {
        $address = RecordAddress::parse($address);

        return $this->get($address->kind)->read($address, $actor);
    }

    protected function kind(): string
    {
        return 'Druh záznamu';
    }

    protected function type(): string
    {
        return RecordKind::class;
    }

    /** Jméno druhu přichází ze vstupu (adresa, volání nástroje), proto je neznámý druh odmítnutí. */
    protected function missing(string $name): Throwable
    {
        return new Rejection(
            'unknown_record_kind',
            "Druh záznamu {$name} neexistuje, nic se nenačetlo. Povolené druhy: ".implode(', ', $this->names()).'.',
            ['kinds' => $this->names()],
        );
    }

    private static function requireExclusion(RecordKind $kind): void
    {
        $untouched = self::returnsQueryUntouched($kind);

        if (! $kind instanceof NothingToExclude) {
            if ($untouched) {
                throw new LogicException(sprintf('Druh záznamu %s nic nevyřazuje a nemá značku %s s důvodem.', $kind->name(), NothingToExclude::class));
            }

            return;
        }

        if (! $untouched) {
            throw new LogicException(sprintf('Druh záznamu %s nese značku %s, ale v excluded() dotaz mění; značku odeber.', $kind->name(), NothingToExclude::class));
        }
        if (trim($kind->nothingToExcludeBecause()) === '') {
            throw new LogicException(sprintf('Druh záznamu %s nese značku %s bez důvodu.', $kind->name(), NothingToExclude::class));
        }
    }

    /**
     * Je tělo `excluded()` jen vrácení dotazu, který dostalo? Čte zdroják metody, protože zvenčí
     * se prázdná hranice od hranice, která tomuhle aktérovi nic nevyřadila, nepozná.
     */
    private static function returnsQueryUntouched(RecordKind $kind): bool
    {
        $method = new ReflectionMethod($kind, 'excluded');
        $lines = is_string($method->getFileName()) ? file($method->getFileName()) : false;

        if ($lines === false || $method->getStartLine() === false || $method->getEndLine() === false) {
            throw new LogicException(sprintf('Zdroják %s::excluded() nejde přečíst, hranici nejde ověřit.', $kind::class));
        }

        $code = '';
        foreach (token_get_all('<?php '.implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1))) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true) ? '' : $token[1]) : $token;
        }

        return substr($code, (int) strpos($code, '{')) === '{return$'.$method->getParameters()[0]->getName().';}';
    }
}
