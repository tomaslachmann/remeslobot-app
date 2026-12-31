<?php

namespace App\Domain\Scheduling\Consumers;

use App\Domain\Calendar\Events\CalendarSettingsChanged;
use App\Domain\Company\Events\CompanyCreated;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rules\Events\RuleAgreed;
use App\Domain\Rules\Events\RuleEnded;
use App\Domain\Scheduling\ActivityPlanner;

/**
 * Přepočítá plán činností ({@see ActivityPlanner}), když se změní, z čeho vychází: nová firma, dohody a pracovní doba firmy.
 * Dohoda začíná platit zápisem a končí jen zápisem, takže každou změnu ohlásí `rule.agreed`, nebo `rule.ended`. Pracovní
 * dobu člena žádná činnost nečte.
 */
final readonly class ReplanActivities implements Consumer
{
    /** Kurzor na dnešek posunula migrace, která naplánovala stávající firmy. */
    public const string NAME = 'scheduling.replan';

    private const array CHANGES = [CompanyCreated::class, RuleAgreed::class, RuleEnded::class, CalendarSettingsChanged::class];

    public function __construct(private ActivityPlanner $planner) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        if (array_any(self::CHANGES, fn (string $type): bool => $event->is($type))) {
            $this->planner->replan($event->companyId);
        }
    }
}
