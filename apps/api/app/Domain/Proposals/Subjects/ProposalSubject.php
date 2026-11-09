<?php

namespace App\Domain\Proposals\Subjects;

use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\Named;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Kam návrh patří: místnost, později rozhovor (#42). Do subjektu jde po rozhodnutí událost
 * `proposal.settled`, na kterou navazuje další tah parťáka (#29). Každý subjekt je modul
 * v podsložce `Subjects/<Subjekt>` registrovaný pod {@see ProposalsServiceProvider::SUBJECTS}.
 */
interface ProposalSubject extends Named
{
    /**
     * Subjekt s tímto ID ve firmě z kontextu existuje.
     *
     * @throws ModelNotFoundException ID není UUID, nebo patří jiné firmě (404)
     */
    public function assertExists(string $id): void;

    /**
     * Zákazník, kterého se subjekt týká ({@see ConcernsCustomer}): kroky systému nad návrhem ho
     * deklarují, takže pod stropem neprojdou za jiného zákazníka. `null` = subjekt zákazníka nemá.
     *
     * @throws ModelNotFoundException ID není UUID, nebo patří jiné firmě (404)
     */
    public function customerId(string $id): ?string;

    /**
     * Místnost zákazníka u subjektů `$ids` ve firmě z kontextu, hromadně pro výpis návrhů: odkud
     * řemeslník od karty přejde k zákazníkovi (#547). Subjekt bez místnosti ve výsledku chybí.
     *
     * @param  list<string>  $ids  bez duplicit, jak je nese návrh
     * @return array<string, string> ID místnosti podle ID subjektu
     */
    public function roomIds(array $ids): array;

    /**
     * Návrh nad subjektem vidí a zodpoví jen uživatel, jehož ID je ID subjektu (soukromý rozhovor
     * řemeslníka, #219), ne každý člen firmy.
     */
    public function ownedBySubjectUser(): bool;

    /**
     * Nad kým se parťák zamyslí, když návrh nad subjektem nevyšel nebo když ho založilo předání tahu
     * (`proposal.settled`, `proposal.raised`, #522). Subjekt s ID ve firmě z kontextu už nemusí
     * existovat, to je `null`, ne výjimka. `null` = subjekt podnět nemá.
     */
    public function cueSubject(string $id): ?CueSubject;

    /**
     * ID subjektů, které jsou teď s `$id` jeden (přiřazená místnost, #619), včetně `$id`. Návrhy se
     * nepřesouvají, jen se tak čtou, takže po rozpojení zase patří, kam patřily.
     *
     * @return list<string>
     */
    public function mergedIds(string $id): array;
}
