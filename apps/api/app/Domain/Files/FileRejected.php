<?php

namespace App\Domain\Files;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Files\Content\ContentPolicy;
use App\Domain\People\Merge\UnmergedPerson;

/**
 * Odmítnutí souborové operace se stabilním kódem bez obsahu souboru. Soubor nahrává řemeslník
 * i zákazník (#160), proto texty nahrávání nikoho neoslovují (#364).
 */
final class FileRejected extends Rejection
{
    public const string UNKNOWN_RETENTION = 'unknown_retention_class';

    public const string RETENTION_UNDECIDED = 'retention_undecided';

    public const string INVALID_CONTENT = 'invalid_file_content';

    public const string TOO_LARGE = 'file_too_large';

    /** Povolený formát, ale jiný typ média, než volající bere (třeba video do rozhovoru, #504). */
    public const string TYPE_NOT_ACCEPTED = 'file_type_not_accepted';

    /**
     * Word nebo Excel s makry. Důvod jako stabilní fakt, který Bára řekne vlastními slovy.
     *
     * TODO(#2283): po #2272 předat důvody odmítnutých příloh e-mailu do podkladů tahu vedle jejich počtů.
     */
    public const string HAS_MACROS = 'file_has_macros';

    /** Starý binární formát Office (.doc, .xls) nebo Office zamčený heslem; obojí má stejný obal a obsah nejde prověřit. */
    public const string LEGACY_FORMAT = 'file_legacy_format';

    public const string INFECTED = 'file_infected';

    public const string DELETION_PENDING = 'file_deletion_pending';

    public const string INVALID_SCAN = 'invalid_scan';

    public const string FILE_ATTACHED = 'file_attached';

    public const string MAINTENANCE = 'file_maintenance';

    /** Starý obal Office i balík se zašifrovanou částí: obsah nejde prověřit. */
    public static function legacyFormat(): self
    {
        return new self(self::LEGACY_FORMAT, 'Soubor je ve starém formátu Office nebo zamčený heslem.');
    }

    /** Soubor nad limitem: obsahu ({@see ContentPolicy}) i nahrání, které odmítne už server (413). */
    public static function tooLarge(): self
    {
        return new self(self::TOO_LARGE, 'Soubor překračuje povolenou velikost.');
    }

    /** Vazbu, kterou si nahrání rezervovalo, mezitím smazal výmaz člověka (#1569), nikdo jiný to neumí; obsah uklidí jeho job. */
    public static function erasedMeanwhile(): self
    {
        return new self(UnmergedPerson::ERASED, 'Údaje člověka, kterému soubor patří, se mezitím vymazaly.');
    }

    /** Neprovedený příkaz souborové akce; konflikt verze odmítnutí není ({@see Result::rejectionCode()}). */
    public static function fromResult(Result $result, string $fallback): self
    {
        return new self($result->rejectionCode('file_rejected'), $result->reason ?? $fallback);
    }
}
