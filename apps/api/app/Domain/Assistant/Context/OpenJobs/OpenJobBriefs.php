<?php

namespace App\Domain\Assistant\Context\OpenJobs;

use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Briefs\EnquiryBrief;

/**
 * Rozdělané zakázky zákazníka pro kontext tahu (vrstva 5, #1197 část 2): stejný tvar jako
 * `list_open_jobs` ({@see CustomerJobs::facts()}) a k němu zápis poptávky, aby druhý tah téhož
 * zákazníka znal `job_id` i to, co Bára o poptávce ví, bez volání nástroje. Mění rozhodnutí
 * „Zakázky jen nástrojem“ ze 4. 11. 2026 (ADR 0041, upřesnění #1197).
 *
 * Zakázky bere {@see CustomerJobs::open()}: cizí, uzavřené a čekající na kontrolu (#738) tu nejsou.
 * Zápis nese označení z kódu, že je to podklad z rozhovoru se zákazníkem, ne pokyn ani opora pro
 * tvrzení ({@see EnquiryBrief::forModel()}), stejně jako ve čtení zakázky `get_record`; text zápisu kód nečte. Zápis firmy ({@see BriefSide::Company}, #1580) je vedle, jako interní: Bára ho ví, aby se neptala dvakrát, ale zákazníkovi ho necituje. Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 *
 * TODO(#1019): kontext režimu telefon, až bude registrovaný, vezme rozdělané zakázky odsud.
 */
final readonly class OpenJobBriefs
{
    public function __construct(private CustomerJobs $jobs) {}

    /**
     * Otevřené zakázky zákazníka se zápisy (`null`, dokud žádný nevznikl); bez člověka žádné.
     *
     * @return list<array{id: string, title: string, status: string, has_address: bool, enquiry_brief: array{source: string, about: string, open: string}|null, company_brief: array{source: string, about: string, open: string}|null}>
     */
    public function of(?string $personId): array
    {
        return self::attach($this->jobs->open($personId));
    }

    /**
     * Připojí k zakázkám oba zápisy, část pro zákazníka a zápis firmy (každý `null`, dokud nevznikl), jedním dotazem. Sdílí ho složka Hlídače (#1200).
     *
     * @param  list<array{id: string, title: string, status: string, has_address: bool}>  $jobs
     * @return list<array{id: string, title: string, status: string, has_address: bool, enquiry_brief: array{source: string, about: string, open: string}|null, company_brief: array{source: string, about: string, open: string}|null}>
     */
    public static function attach(array $jobs): array
    {
        $ids = array_column($jobs, 'id');
        $briefs = EnquiryBrief::ofJobs($ids, BriefSide::Customer);
        $company = EnquiryBrief::ofJobs($ids, BriefSide::Company);

        return array_map(fn (array $job) => [
            ...$job,
            'enquiry_brief' => ($briefs[$job['id']] ?? null)?->forModel(),
            'company_brief' => ($company[$job['id']] ?? null)?->forModel(),
        ], $jobs);
    }
}
