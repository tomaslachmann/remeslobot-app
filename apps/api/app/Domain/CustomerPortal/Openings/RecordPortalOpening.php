<?php

namespace App\Domain\CustomerPortal\Openings;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\CustomerPortal\PortalLink;
use App\Support\Database\TransactionLock;

/**
 * „Otevřel“ (#278, jedna cesta pro doklad i nabídku #1538): zákazník otevřel stránku odkazu do portálu (zakázky i na
 * člověka, #1915) a každý předmět, který mu stránka ukazuje a který ještě otevřený není, dostane do svého logu událost
 * „otevřel“ svého druhu ({@see PortalOpening}). Zapíše se jen jednou, při prvním otevření: souběžná otevření téže
 * stránky (i dvou stránek téhož zákazníka) drží zámek a znovu se ptají, co je neotevřené. Zapisuje jen zákazník přes
 * odkaz, nikdy řemeslník v aplikaci ani parťák. Zakázku i zákazníka bere z odkazu a strop odkazu je hlídá (`ConcernsJob`, `ConcernsCustomer`): odkaz
 * zakázky deklaruje svou zakázku, odkaz na člověka žádnou. Volný zápis bez dopadu ven (`Free`).
 */
final readonly class RecordPortalOpening implements Action, ConcernsCustomer, ConcernsJob, Free
{
    /** Otevření zapisuje jen zákazník přes svůj odkaz. */
    public const string CUSTOMER_ONLY = 'portal_opening_customer_only';

    /** Vstup záznamu příkazu je jen ID odkazu, ne model (bez otisku tokenu a údajů příjemce). */
    public string $linkId;

    public function __construct(PortalLink $link)
    {
        $this->linkId = $link->id;
    }

    // Třída je readonly a strop volá `jobId()` i `customerId()` zvlášť, proto odkaz načítáme při každém dotazu znovu
    // (jeden primární klíč, v rámci firmy akce); `handle` ho načte jen jednou.
    public function jobId(): ?string
    {
        return $this->link()->withJob(fn (string $jobId): string => $jobId, fn (): ?string => null);
    }

    public function customerId(): string
    {
        return $this->link()->customerId();
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::CustomerLink || $context->actor->id === null) {
            throw new Rejection(self::CUSTOMER_ONLY, 'Otevření v portálu zapisuje jen zákazník přes svůj odkaz.');
        }
        // Zámek podle zákazníka odkazu: doklady, které ukazují dvě stránky zároveň (faktura přiřazená k zakázce na odkazu
        // zakázky i na odkazu na člověka, #1918), patří témuž zákazníkovi, takže se „otevřel“ nezapíše dvakrát.
        $link = $this->link();
        TransactionLock::acquire('portal_opening', "{$context->companyId()}:{$link->customerId()}");
        $openings = app(PortalOpenings::class);
        $recorded = [];
        foreach ($openings->unopened($link) as $kind => $ids) {
            foreach ($ids as $id) {
                $openings->get($kind)->record($context, $id);
                $recorded[] = $id;
            }
        }

        return ['opened' => $recorded];
    }

    /** Odkaz akce, načtený ve firmě akce (odkaz jiné firmy nenajde, 404). */
    private function link(): PortalLink
    {
        return PortalLink::query()->findOrFail($this->linkId);
    }
}
