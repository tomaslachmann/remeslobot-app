<?php

namespace App\Domain\CustomerPortal\Openings;

use App\Domain\Actions\Actions;
use App\Domain\CustomerPortal\CustomerPortalServiceProvider;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Events\EventLog;
use App\Support\Registry\NamedRegistry;
use App\Support\Tenancy\CompanyContext;

/**
 * Registr druhů předmětů, jejichž otevření v portálu se zapisuje (pod {@see CustomerPortalServiceProvider::OPENINGS}),
 * a vstup jediné cesty „otevřel“ ({@see self::record()}).
 *
 * @extends NamedRegistry<PortalOpening>
 */
final class PortalOpenings extends NamedRegistry
{
    /**
     * Zákazník otevřel stránku platného odkazu `$link`: předměty, které ukazuje a které ještě otevřené nejsou, dostanou
     * „otevřel“ akcí {@see RecordPortalOpening} za příjemce odkazu. Když je všechno otevřené, žádná akce neběží, ať
     * každé zobrazení stránky nezakládá záznam příkazu.
     */
    public function record(PortalLink $link): void
    {
        // TODO(#1907): otevření dokladů přes odkaz na člověka (bez zakázky) se zatím nezapisuje.
        $link->withJob(function (string $jobId) use ($link): void {
            $actor = CompanyContext::run($link->company_id, fn () => $this->unopened($jobId) === [] ? null : app(PortalLinks::class)->actor($link));
            if ($actor !== null) {
                app(Actions::class)->run($actor, new RecordPortalOpening($jobId));
            }
        }, function (): void {});
    }

    /**
     * Předměty, které stránka zakázky `$jobId` ukazuje a které ještě nikdo přes portál neotevřel (nemají událost
     * „otevřel“ svého druhu). Volá se v kontextu firmy.
     *
     * @return array<string, list<string>> jméno druhu => ID neotevřených předmětů; druh bez nich chybí
     */
    public function unopened(string $jobId): array
    {
        $log = app(EventLog::class);
        $unopened = [];
        foreach ($this->all() as $opening) {
            $shown = $opening->shown($jobId);
            $ids = array_values(array_diff($shown, array_keys($log->latestOf($opening->event(), $shown))));
            if ($ids !== []) {
                $unopened[$opening->name()] = $ids;
            }
        }

        return $unopened;
    }

    protected function kind(): string
    {
        return 'Otevření v portálu';
    }

    protected function type(): string
    {
        return PortalOpening::class;
    }
}
