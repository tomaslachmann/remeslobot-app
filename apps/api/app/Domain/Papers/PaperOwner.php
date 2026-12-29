<?php

namespace App\Domain\Papers;

use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Company\Company;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\People\PersonCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Komu dokument patří: zakázka, nebo bez ní přímo člověk (vzor dokladu, ADR 0002), a zákazník, který z toho plyne.
 * Jediné místo, které vazbu při zápisu ověří a zamkne: člověk, pak zakázka, až po nich dokument. Dokument je volný
 * text o zákazníkovi, takže k vymazanému se odmítne (`person_erased`) a ke sloučenému taky (`person_merged`).
 */
final readonly class PaperOwner
{
    private function __construct(public ?string $jobId, public ?string $personId, public Person $customer) {}

    /**
     * @throws Rejection vazba není právě jedna, vymazaný nebo sloučený člověk
     * @throws ConflictException zakázka mezitím přešla na jiného zákazníka
     * @throws ModelNotFoundException cizí nebo neexistující zakázka či člověk (404)
     */
    public static function lock(?string $jobId, ?string $personId): self
    {
        if ($jobId !== null && $personId !== null) {
            // Odmítne se tak jako tak; vymazaný se ale musí poznat dřív, jinak by text o něm zůstal ve vstupu příkazu (#1570).
            UnmergedPerson::share($personId);
            JobCustomer::shareForText($jobId);
        }
        if (($jobId === null) === ($personId === null)) {
            throw new Rejection('owner_required', 'Dokument musí patřit buď zakázce, nebo člověku, ne oběma a ne nikomu.');
        }
        if ($jobId !== null) {
            $job = JobCustomer::shareForText($jobId);

            return new self($job->id, null, $job->customer()->firstOrFail());
        }
        $person = UnmergedPerson::share((string) $personId);

        return new self(null, $person->id, $person);
    }

    /**
     * Zákazník, kterého se příkaz nad dokumentem týká ({@see ConcernsCustomer}), bez zámku; bez vazby `null`.
     *
     * @throws ModelNotFoundException cizí nebo neexistující zakázka či člověk (404)
     */
    public static function customerId(?string $jobId, ?string $personId): ?string
    {
        return match (true) {
            $jobId !== null => JobCustomer::of($jobId),
            $personId !== null => PersonCustomer::of($personId),
            default => null,
        };
    }

    /**
     * Čeho se dokument týká pro dohody: jeho zakázky, nebo bez ní přímo jeho člověka (sloučený vede na výsledného).
     * Vyplněné je právě jedno z obou, hlídá to CHECK `papers_owner_check`.
     *
     * @throws ModelNotFoundException člověk ve firmě není
     */
    public static function subject(Paper $paper): EntityRef
    {
        return $paper->job_id !== null ? Job::ref($paper->job_id) : Person::ref(PersonCustomer::of((string) $paper->person_id));
    }

    /**
     * Firma a zákazník, jak je dokument zafixuje ({@see Parties}). Zákazník bez fakturačního názvu i jména nese kontakt,
     * kterým se ukazuje v aplikaci, protože z uloženého snímku by ho PDF už nezjistilo.
     *
     * @return array{company: array<string, mixed>, customer: array<string, mixed>}
     */
    public function parties(): array
    {
        $customer = Parties::person($this->customer);

        return [
            'company' => Parties::supplier(Company::current(), null),
            'customer' => [...$customer, 'name' => $customer['name'] ?? $this->customer->shownName()],
        ];
    }
}
