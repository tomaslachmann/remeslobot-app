<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Support\Registry\Named;
use Carbon\CarbonImmutable;

/**
 * Otevřené věci jednoho agregátu ve složce (CONTEXT: Složka): termíny, čekající návrhy, později
 * nabídky (#47) a doklady (#48, #52). Modul v podsložce `OpenItems/<Agregát>` registrovaný pod
 * {@see AssistantServiceProvider::OPEN_ITEMS}; jeho jméno je jméno části složky. Složka se podle
 * druhu nevětví: nový druh = nový modul a registrace.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
interface OpenItemSource extends Named
{
    /**
     * Otevřené věci subjektu v okamžiku `$now`, nejvýš `$limit`, ve firmě z `CompanyContext::run()`
     * volajícího. Prázdné, když se agregát subjektu netýká. Časy v pásmu firmy.
     *
     * @param  Focus  $focus
     * @return list<array<string, mixed>>
     */
    public function of(array $focus, CarbonImmutable $now, int $limit): array;
}
