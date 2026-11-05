<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

/**
 * Proč se má parťák zamyslet (CONTEXT: Podnět, ADR 0044). Stejné hodnoty hlídá CHECK
 * `assistant_cues_kind_check`.
 */
enum CueKind: string
{
    /** Událost logu, kterou její typ označí jako podnět (`Cueing`); `source_ref` je ID události. */
    case Event = 'event';
    /** Vypršení lhůty agregátu; čeká na své `due_at`. */
    case Timer = 'timer';
    /** Vlastní „podívej se znovu“ z dřívějšího tahu. */
    case Revisit = 'revisit';
    /** Čas porady. */
    case Clock = 'clock';

    /**
     * Druhy, které budí hned, jakmile vzniknou: něco se stalo, takže parťák o tom přemýšlí teď
     * (rozhodnutí zakladatele 3. 11. 2026: „Každá událost“). Ostatní čekají na svůj čas a budí je
     * plánovač; TODO(#534).
     *
     * @return list<self>
     */
    public static function wakingAtOnce(): array
    {
        return [self::Event];
    }

    /**
     * Druhy, které se počítají do stropů počtu tahů. `timer` je mezi nimi, i když čeká na svůj čas
     * jako `revisit`: je to reakce na to, co se u subjektu děje, a lhůt může být za den hodně. Porada
     * je mimo: je to pevný čas dne, ne reakce, a sama se opakovat nemůže.
     *
     * @return list<self>
     */
    public static function capped(): array
    {
        return [self::Event, self::Timer, self::Revisit];
    }
}
