<?php

namespace App\Domain\Assistant\Tools\Memories;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKinds;
use Illuminate\Support\Str;

/**
 * Paměť, na kterou Bára ukazuje adresou (#905): adresu má u každé věci, kterou si pamatuje, i u
 * řádku hledání v Šuplíku. Zapomenout nebo opravit smí jen to, co před tím, s kým mluví, drží:
 * čte se stejnou cestou jako `get_record`, takže hranice paměti platí i tady (zvyky kolegy
 * nedrží, zapomenuté a nahrazené také ne). Sdílí ji `forget_memory` a pole `replaces` u `remember`.
 */
final readonly class HeldMemoryAddress
{
    /** Pro Báru, když adresa neukazuje na paměť, kterou drží. */
    public const string NOT_HELD = 'Tohle si nepamatuješ. Adresu ber z řádku své paměti nebo z hledání v záznamech '.MemoriesRecordKind::NAME.' tak, jak přišla.';

    public function __construct(private RecordKinds $kinds) {}

    /**
     * ID paměti na adrese `$address`, jak ji poslal model; `null`, když to adresa paměti není nebo
     * ji Bára před tím, za koho jedná, nedrží. Volá se ve firmě z `CompanyContext::run()`.
     */
    public function id(string $address, Actor $actor): ?string
    {
        // Jen adresa, ne holé UUID (#1349 kolo 5): paměť se maže, tak ji Bára musí poslat tak, jak ji viděla u řádku.
        $id = Str::isUuid(trim($address)) ? null : RecordAddress::idOf($address, MemoriesRecordKind::NAME);
        if ($id === null) {
            return null;
        }
        try {
            return $this->kinds->row((new RecordAddress(MemoriesRecordKind::NAME, $id))->toString(), $actor) === null ? null : $id;
        } catch (Rejection) {
            // Druh paměti registr nezná: paměť, kterou by Bára držela, není.
            return null;
        }
    }
}
