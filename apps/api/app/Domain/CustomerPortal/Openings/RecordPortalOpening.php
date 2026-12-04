<?php

namespace App\Domain\CustomerPortal\Openings;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Jobs\JobCustomer;
use App\Support\Database\TransactionLock;

/**
 * „Otevřel“ (#278, jedna cesta pro doklad i nabídku #1538): zákazník otevřel stránku portálu zakázky a každý předmět,
 * který mu stránka ukazuje a který ještě otevřený není, dostane do svého logu událost „otevřel“ svého druhu
 * ({@see PortalOpening}). Zapíše se jen jednou, při prvním otevření: souběžná otevření téže zakázky drží zámek a znovu
 * se ptají, co je neotevřené. Zapisuje jen zákazník přes odkaz, nikdy řemeslník v aplikaci ani parťák; zakázku hlídá
 * strop odkazu (`ConcernsJob`). Volný zápis bez dopadu ven (`Free`).
 */
final readonly class RecordPortalOpening implements Action, ConcernsCustomer, ConcernsJob, Free
{
    /** Otevření zapisuje jen zákazník přes svůj odkaz. */
    public const string CUSTOMER_ONLY = 'portal_opening_customer_only';

    public function __construct(public string $jobId) {}

    public function jobId(): string
    {
        return $this->jobId;
    }

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::CustomerLink || $context->actor->id === null) {
            throw new Rejection(self::CUSTOMER_ONLY, 'Otevření v portálu zapisuje jen zákazník přes svůj odkaz.');
        }
        TransactionLock::acquire('portal_opening', "{$context->companyId()}:{$this->jobId}");
        $openings = app(PortalOpenings::class);
        $recorded = [];
        foreach ($openings->unopened($this->jobId) as $kind => $ids) {
            foreach ($ids as $id) {
                $openings->get($kind)->record($context, $id);
                $recorded[] = $id;
            }
        }

        return ['opened' => $recorded];
    }
}
