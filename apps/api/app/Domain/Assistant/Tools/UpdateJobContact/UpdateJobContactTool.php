<?php

namespace App\Domain\Assistant\Tools\UpdateJobContact;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobOrCustomer;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\UpdateJobContact\Operations\JobContactOperation;
use App\Domain\Assistant\Tools\UpdateJobContact\Operations\JobContactOperations;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;

/**
 * Nástroj na kontaktní osobu zakázky `update_job_contact` (#1567, story #1562 UC-8): řemeslník větou řekne, kdo za
 * zákazníka zakázky píše. Co se stane, určuje povinný argument `operation`: operace jsou moduly v registru
 * {@see JobContactOperations}, nástroj jen určí zakázku a najde operaci. Zakázku vezme z `job_id`, jinak ze zákazníka
 * (`name`, `person_id`) jeho jedinou otevřenou zakázku; má-li jich víc nebo žádnou, nic se nezapíše a Bára se zeptá
 * (pravidlo sdílené s dalšími nástroji v {@see JobOrCustomer}). Samostatný nástroj, ne pole `update_job`: kontaktní
 * osoba je vazba na člověka s vlastním přidáním a odebráním, odebrání je vážný krok s kartou (`confirm_until_granted`).
 * Jen v rozhovoru s řemeslníkem: zákazník kontaktní osobu nezapisuje, jen ji předá (`ask_tradesman`).
 *
 * Třída rizika nástroje je přidání (volná za uživatele) u všech operací: odebrání (#1922) je vždy karta, kterou zakládá
 * operace `remove`, takže brána nic nepřidává a o odebrání rozhodne řemeslník kartou.
 */
final readonly class UpdateJobContactTool implements TurnTool
{
    public const string NAME = 'update_job_contact';

    /** Pole s ID kontaktní osoby; `person_id` a `name` určují zákazníka zakázky. */
    public const string CONTACT = 'contact_person_id';

    private const string NOT_CHANGED = 'Nic se nezměnilo: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_JOB = self::NOT_CHANGED.'zakázku ve firmě nenajdu. Pošli job_id zakázky, nebo zákazníka v name či person_id; najdeš je přes '.SearchRecordsTool::NAME.'.';

    /** `%s` je jméno zákazníka. TODO(#746): změna textu pro model bez evalu. */
    public const string NO_OPEN_JOB = self::NOT_CHANGED.'%s nemá žádnou otevřenou zakázku. Zeptej se řemeslníka, ke které zakázce kontaktní osoba patří, a pošli její job_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WHICH = self::NOT_CHANGED.'zákazník má víc otevřených zakázek. Zeptej se řemeslníka, ke které kontaktní osoba patří, a nabídni mu zakázky z výpisu. '
        .'Pak pošli '.self::NAME.' znovu s jejím job_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string AFTER_CANDIDATES = self::NOT_CHANGED.'pošli '.self::NAME.' znovu s person_id zákazníka, kterého řemeslník myslí; když to z jeho slov není jasné, zeptej se ho.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Přidá k zakázce kontaktní osobu, když ti řemeslník řekne, že za zákazníka zakázky píše nebo volá někdo jiný, a odebere ji, když už nepíše. '
        .'operation: %s. Zakázku pošli v job_id; když ji neznáš, pošli zákazníka v name nebo person_id a vezme se jeho jediná otevřená zakázka. '
        .'Kontaktní osoba smí u této zakázky jednat za zákazníka (nabídka a termíny přes odkaz do portálu); zákazníkem zakázky zůstává původní zákazník. Zákazníkovi nic neodchází.';

    public function __construct(private JobContactOperations $operations) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $description = sprintf(self::DESCRIPTION, implode('; ', array_map(fn (JobContactOperation $operation): string => $operation->description(), $this->operations->all())));
        $text = fn (string $description) => ['type' => ['string', 'null'], 'description' => $description];

        return new Tool(self::NAME, $description, json_encode([
            'type' => 'object',
            'properties' => [
                'operation' => ['type' => 'string', 'enum' => $this->operations->names(), 'description' => 'Co s kontaktní osobou zakázky udělat.'],
                'job_id' => $text('Zakázka firmy z search_records nebo get_record; null, když znáš jen zákazníka.'),
                'name' => ['type' => ['string', 'null'], 'maxLength' => 120, 'description' => 'Jméno zákazníka zakázky v 1. pádě, když job_id nemáš; jinak null.'],
                'person_id' => $text('ID nebo adresa zákazníka zakázky (people/…) z předchozího výsledku, když job_id nemáš; jinak null.'),
                self::CONTACT => $text('ID nebo adresa (people/…) člověka, který za zákazníka píše, z hledání, ze záznamu nebo z výsledku record_person.'),
            ],
            'required' => ['operation', 'job_id', 'name', 'person_id', self::CONTACT],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function riskType(): string
    {
        return AddJobContact::class;
    }

    /**
     * Zákazník zakázky, kterou volání určí stejně jako běh ({@see self::job()}); bez jisté zakázky žádný. Akce
     * {@see AddJobContact} se týká zákazníka zakázky a brána musí rozhodnout pro téhož, i když Bára poslala jen zákazníka.
     */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, function () use ($call, $turn): ?string {
            $job = self::job($call, $turn);

            return $job instanceof Job ? $job->customer_person_id : null;
        });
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
        // Operaci z výčtu hlídá schéma nástroje ještě před během.
        $operation = $call->input['operation'] ?? null;
        $job = CompanyContext::run($run->turn->companyId, fn (): Job|ToolOutcome => self::job($call, $run->turn));

        return $job instanceof ToolOutcome ? $job : $this->operations->get(is_string($operation) ? $operation : '')->run($job, $call, $run);
    }

    /** Zakázka z `job_id`, jinak jediná otevřená zakázka zákazníka, jinak rada modelu. Volá se ve firmě tahu. */
    private static function job(ToolCall $call, AssistantTurn $turn): Job|ToolOutcome
    {
        $owner = JobOrCustomer::of($call, $turn, self::NAME, self::NO_JOB, self::AFTER_CANDIDATES);

        return $owner instanceof Person ? JobOrCustomer::openJob($owner, self::NAME, self::NO_OPEN_JOB, self::WHICH) : $owner;
    }
}
