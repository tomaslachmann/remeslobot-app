<?php

namespace App\Domain\Assistant\Tools\AssignDocumentToJob;

use App\Domain\Actions\Actions;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Documents\Actions\AssignDocumentToJob;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;

/**
 * Řemeslník chce fakturu bez zakázky mít u zakázky („přiřaď ji ke koupelně“): `assign_document_to_job(job_id,
 * document_number)` (#1882, story #1659). Zakázku určí model z hledání; kandidáti jsou vystavené doklady jejího
 * zákazníka bez zakázky, které nic neopravují (dobropis jde s fakturou sám). Jediný, nebo ten s číslem; jinak se Bára
 * zeptá s výpisem čísel. Zapisuje se rovnou bez karty, jako koncept dokladu ({@see AssignDocumentToJob}: jen zařazení,
 * nic ven); co Bára smí sama, řídí dohody. Jen v režimu řemeslník.
 */
final readonly class AssignDocumentToJobTool implements TurnTool
{
    public const string NAME = 'assign_document_to_job';

    public const string NOT_ASSIGNED = 'Doklad se k zakázce nepřiřadil: ';

    /** TODO(#746): text pro model bez evalu. */
    public const string NO_JOB = self::NOT_ASSIGNED.JobPerson::NOT_FOUND;

    /** Zákazník zakázky má vymazané údaje (#297): jeho doklady Bára sama nepoužívá. TODO(#746): text pro model bez evalu. */
    public const string ERASED = self::NOT_ASSIGNED.'zákazník téhle zakázky má vymazané osobní údaje a jeho doklady už nepřiřazuješ. Řekni to řemeslníkovi.';

    /** TODO(#746): text pro model bez evalu. */
    public const string NONE = self::NOT_ASSIGNED.'zákazník téhle zakázky nemá žádný vystavený doklad bez zakázky. Řekni to řemeslníkovi.';

    /** TODO(#746): text pro model bez evalu. */
    public const string WHICH = self::NOT_ASSIGNED.'zákazník má víc dokladů bez zakázky: %s. Zeptej se řemeslníka, který myslí, a pošli jeho document_number.';

    /** TODO(#746): text pro model bez evalu. */
    public const string UNKNOWN = self::NOT_ASSIGNED.'doklad %s mezi doklady zákazníka bez zakázky není, bez zakázky má: %s. Zeptej se řemeslníka, který myslí.';

    /** TODO(#746): text pro model bez evalu. */
    public const string ASSIGNED = 'Doklad %s je teď u zakázky (job_id %s). Číslo, obsah ani PDF dokladu se nezměnily. Řekni řemeslníkovi, ke které zakázce jsi ho přiřadila.';

    /** TODO(#746): text pro model bez evalu. */
    private const string DESCRIPTION = 'Přiřadí vystavený doklad (fakturu), který je na zákazníka bez zakázky, k jeho zakázce, když to řemeslník chce. '
        .'Jde to jen u zakázky téhož zákazníka a jen jednou: doklad, který už u zakázky je, se nepřeřadí. Na dokladu se nic jiného nezmění, dobropisy k němu jdou s ním. '
        .'Když má zákazník víc dokladů bez zakázky, vrátí jejich čísla a ty se zeptej, který myslí.';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'job_id' => ['type' => 'string', 'description' => 'ID zakázky, ke které doklad patří (z výsledku hledání nebo kontextu).'],
            'document_number' => ['type' => ['string', 'null'], 'description' => 'Číslo dokladu, když ho řemeslník řekl nebo je z výpisu tohoto nástroje; jinak null.'],
        ]), StrictSchema::JSON_FLAGS), strict: true);
    }

    public function riskType(): string
    {
        return AssignDocumentToJob::class;
    }

    /** Zákazník zakázky z `job_id`: jen jeho doklady jdou přiřadit, takže strop dohod platí pro zákazníka dokladu. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::ofJob($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $chosen = CompanyContext::run($run->turn->companyId, fn (): array|ToolOutcome => self::chosen($call, $run));
        if ($chosen instanceof ToolOutcome) {
            return $chosen;
        }
        [$document, $number, $jobId] = $chosen;
        $result = $this->actions->run($run->actor(), new AssignDocumentToJob($document, $jobId), InvocationKeys::fromMessage(self::NAME, $run->turn->lastInput(), $document, $jobId));

        return $result->ok()
            ? ToolOutcome::fromAction($result, sprintf(self::ASSIGNED, $number, $jobId))
            : ToolOutcome::fromAction($result, self::NOT_ASSIGNED.(string) $result->reason);
    }

    /**
     * Doklad a zakázka z volání: `[ID dokladu, jeho číslo, ID zakázky]`, nebo rada modelu.
     *
     * @return array{0: string, 1: string, 2: string}|ToolOutcome
     */
    private static function chosen(ToolCall $call, ToolRun $run): array|ToolOutcome
    {
        $jobId = JobPerson::knownJobId($call, $run->turn);
        if ($jobId === null) {
            return ToolOutcome::error(self::NO_JOB);
        }
        if (JobCustomer::erased($jobId)) {
            return ToolOutcome::error(self::ERASED);
        }
        $candidates = array_values(array_filter(
            JobDocumentChoice::issuedOf(Person::query()->findOrFail(Job::query()->findOrFail($jobId)->customer_person_id)),
            fn (Document $document) => $document->job_id === null && $document->original_document_id === null,
        ));
        if ($candidates === []) {
            return ToolOutcome::error(self::NONE);
        }
        $number = $call->input['document_number'] ?? null;
        $document = JobDocumentChoice::pick($candidates, $number);
        if ($document === null) {
            $listed = implode(', ', array_map(fn (Document $candidate) => IssuedPayment::of($candidate)->documentNumber, $candidates));

            return ToolOutcome::error(JobDocumentChoice::named($number) ? sprintf(self::UNKNOWN, is_scalar($number) ? (string) $number : '', $listed) : sprintf(self::WHICH, $listed));
        }

        return [$document->id, IssuedPayment::of($document)->documentNumber, $jobId];
    }
}
