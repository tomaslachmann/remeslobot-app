<?php

namespace App\Domain\Assistant\Tools\Memories;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKinds;

/**
 * Paměť, na kterou Bára ukazuje adresou (#905): adresu má u každé věci, kterou si pamatuje, i u
 * řádku hledání v Šuplíku. Zapomenout nebo opravit smí jen to, co před tím, s kým mluví, drží:
 * čte se stejnou cestou jako `get_record`, takže hranice paměti platí i tady (zvyky kolegy
 * nedrží, zapomenuté a nahrazené také ne). Sdílí ji `forget_memory` a pole `replaces` u `remember`.
 */
final readonly class HeldMemoryAddress
{
    /** Pro Báru, když adresa neukazuje na paměť, kterou drží. */
    public const string NOT_HELD = 'Takovou paměť nedržíš. Adresu ber z řádku své paměti nebo z hledání v záznamech '.MemoriesRecordKind::NAME.' tak, jak přišla.';

    public function __construct(private RecordKinds $kinds) {}

    /**
     * ID paměti na adrese `$address`, jak ji poslal model; `null`, když to adresa paměti není nebo
     * ji Bára před tím, za koho jedná, nedrží. Volá se ve firmě z `CompanyContext::run()`.
     */
    public function id(string $address, Actor $actor): ?string
    {
        try {
            $parsed = RecordAddress::parse($address);
            if ($parsed->kind !== MemoriesRecordKind::NAME) {
                return null;
            }

            return $this->kinds->row($parsed->toString(), $actor) === null ? null : $parsed->id;
        } catch (Rejection) {
            // Text, který adresa není.
            return null;
        }
    }
}
