<?php

namespace App\Domain\Drawer\Sections\Agreements;

use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Rules\Book\RuleBookEntry;
use App\Domain\Rules\Kinds\Autonomy\AutonomyRules;

/**
 * Přihrádka Dohody, jak ji čte aplikace ({@see Agreements}): pět oddílů v pevném pořadí návrhu 33.
 */
final readonly class AgreementsOverview
{
    /**
     * @param  list<array{area: string, level: string, allows: bool}>  $autonomy  co smí Bára sama podle dohod firmy ({@see AutonomyRules::overview()})
     * @param  list<RuleBookEntry>  $rules  platné dohody od nejnovější
     * @param  RecordPage  $learned  první stránka pamětí, které čtenář smí vidět, od nejnovější
     * @param  list<OpenProposal>  $waiting  návrhy dohod, které čekají na „ano“, od nejstaršího
     * @param  list<array{code: string, per_day?: int, from?: string, until?: string}>  $fixedBoundaries
     */
    public function __construct(
        public array $autonomy,
        public array $rules,
        public RecordPage $learned,
        public array $waiting,
        public array $fixedBoundaries,
    ) {}
}
