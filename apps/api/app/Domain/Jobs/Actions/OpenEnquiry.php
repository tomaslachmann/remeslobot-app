<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobSources;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\PersonCustomer;
use App\Domain\Rooms\ReturnedAssignment;
use App\Support\Database\TransactionLock;

/**
 * Poptávka zákazníka z rozhovoru, když žádost nepatří k otevřené zakázce zákazníka: založí ji
 * nástroj podržení termínu (rozhodnutí manažera G5 k #345) nebo nástroj nové poptávky i bez
 * termínu (#445, zakladatel: „Ano, z každé nové žádosti“). Je to totéž založení jako
 * {@see CreateJob}, vždy jako poptávka (`JobStatusPolicy::allowsInitial`): bez místa realizace,
 * stavu i důvodu. Zákazník je zákazník tahu, nikdy argument modelu; pod stropem brány ho `Actions::run`
 * ověří proti rozsahu (`ConcernsCustomer`).
 *
 * Třída rizika je volná (zápis bez dopadu ven: poptávka zákazníkovi nic neslibuje, přijetí
 * i odmítnutí rozhoduje řemeslník). `CreateJob` v rozhovoru se zákazníkem zůstává na povolení:
 * tuhle akci zakládají jen nástroje podržení a nové poptávky, což drží architektonický test.
 *
 * Poptávka vždy vzniká v tahu, proto nese tah a jeho místnost: tah, který mezitím předběhlo vrácení přiřazení,
 * ji pod zámkem místnosti nezaloží. Jinak by vznikla až po zpracování vrácení a kontrolu řemeslníka by minula (#738).
 *
 * Strop poptávek od zákazníka (rozhodnutí zakladatele 16. 11. 2026 k #235: „3 za den (Recommended)“): jednomu
 * zákazníkovi (člověku, tedy jednomu číslu) vzniknou z rozhovoru nejvýš {@see self::PER_DAY} poptávky za den firmy.
 * Nad stropem akce poptávku nezaloží a výsledek řekne Báře jen fakt, že o práci rozhodne řemeslník (jak to předat, říká
 * cesta tahu, ne akce); hlídá to tahle akce, takže platí pro každý nástroj, který poptávku zakládá. Poptávky
 * z rozhovoru jsou zakázky zákazníka se zdrojem z kanálu ({@see JobSources}), ruční zakázky řemeslníka se nepočítají.
 * Souběžná založení pro téhož zákazníka (dvě místnosti) jdou za sebou pod zámkem zákazníka.
 *
 * Název ve vstupu příkazu po výmazu člověka rediguje `JobsErasureStep` (#1570, ADR 0040).
 */
final readonly class OpenEnquiry implements Action, ConcernsCustomer, Free, PersonalInput
{
    /** Kolik poptávek z rozhovoru smí jednomu zákazníkovi vzniknout za den firmy (#235). */
    public const int PER_DAY = 3;

    /** Kód odmítnutí nad stropem. */
    public const string LIMIT_REACHED = 'enquiry_daily_limit';

    /** Důvod odmítnutí nad stropem: dostane ho Bára ve výsledku nástroje (návrh §1.3, instruktivní text). */
    public const string LIMIT_REASON = 'Zákazník dnes došel na strop nových poptávek ('.self::PER_DAY.' za den), další dnes nezakládej. Tahle se '
        .'nezaložila a o téhle práci musí rozhodnout řemeslník; zákazníkovi neříkej, že je zapsaná.';

    public function __construct(
        public string $customerPersonId,
        public string $title,
        public string $sourceChannel,
        public string $turnRoomId,
        public string $turnId,
    ) {}

    public static function personalInput(): array
    {
        return ['title'];
    }

    public function customerId(): string
    {
        return PersonCustomer::of($this->customerPersonId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        // Člověk před místností, ve stejném pořadí jako sloučení lidí: jinak by se se sloučením zamkly navzájem.
        UnmergedPerson::share($this->customerPersonId);
        ReturnedAssignment::refuseOvertaken($context, $this->turnRoomId, $this->turnId);
        TransactionLock::acquire('enquiry_daily_limit', "{$context->companyId()}:{$this->customerPersonId}");
        if ($this->openedToday() >= self::PER_DAY) {
            throw new Rejection(self::LIMIT_REACHED, self::LIMIT_REASON);
        }

        return (new CreateJob($this->customerPersonId, $this->title, sourceChannel: $this->sourceChannel))->handle($context);
    }

    /** Poptávky z rozhovoru, které zákazníkovi vznikly dnes (den firmy). */
    private function openedToday(): int
    {
        $day = Company::current()->dayOf(now());

        return Job::query()
            ->where('customer_person_id', $this->customerPersonId)
            ->where('source_channel', '<>', JobSources::MANUAL)
            ->where('created_at', '>=', $day->start->format('Y-m-d H:i:s.uP'))
            ->where('created_at', '<', $day->end->format('Y-m-d H:i:s.uP'))
            ->count();
    }
}
