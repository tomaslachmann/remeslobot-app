<?php

namespace App\Domain\Assistant\Tools\ListJobs;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Search\TextMatch;
use App\Support\Tenancy\CompanyContext;

/**
 * Čtecí nástroj subjektu `list_jobs` (#345 G5, část 4c; #137): zakázky zákazníka tahu, i uzavřené, od nejnovější
 * po stránkách ({@see CustomerJobs::ofCustomer()}). Rozdělané zakázky nese i kontext tahu (`open_jobs`, #1197), ale ve
 * stavu ze začátku tahu; o uzavřených se model dozví jen tady. Která zakázka je ta pravá, posoudí model a její `id`
 * pošle `get_job_details`. Zápisové nástroje uzavřenou zakázku odmítnou ({@see CustomerJobs::openId()}).
 *
 * Zákazník je vždy zákazník místnosti tahu, nikdy argument modelu. Hledání i kurzor jsou společné se šuplíkem
 * ({@see TextQuery}, {@see RecordQuery}); podpis kurzoru drží zákazníka a filtry, takže jinde neplatí. Čte pod RLS firmy
 * tahu, místnost bez člověka dá prázdný seznam. Režimy jen zákazník a telefon (zakladatel: „Jen customer a phone“).
 */
final readonly class ListJobsTool implements Free, TurnTool
{
    public const string NAME = 'list_jobs';

    /** Kolik zakázek na stránku: s běžnými názvy se stránka vejde do paměti nástrojů zákazníka (3 000 znaků). */
    public const int PAGE = 10;

    private const string OPEN = 'open';

    private const string CLOSED = 'closed';

    public const string NOTHING = 'Zadání neodpovídá žádná zakázka zákazníka.';

    /** Prázdné hledání jako fakt o tom, kde se hledalo: neznamená, že zákazník takovou práci nemá. */
    public const string NOT_FOUND = 'Hledaný text není v názvu ani v adrese žádné zakázky. Práce může být zapsaná jinými slovy nebo v jiném pádě. Kolik zakázek je bez query, říká jobs_without_query.';

    private const string DESCRIPTION = 'Zakázky zákazníka z místnosti od nejnovější, i dřívější dokončené, ztracené a zrušené (id, title, status, has_address, created_on den založení). '
        .'Kontext tahu nese jen otevřené (open_jobs) a počet uzavřených (closed_jobs_count), ve stavu ze začátku tahu: zavolej tenhle nástroj, když zákazník mluví o práci, která v nich není, nebo když potřebuješ stav po změně v tomto tahu. '
        .'Výpis je po stránkách. Termíny, nabídky a doklady i s položkami přečte u jedné zakázky get_job_details. K uzavřené zakázce nejde podržet termín ani nic zapsat.';

    public function __construct(private JobStatusPolicy $policy) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(['type' => 'object', 'properties' => [
            ...self::filters(),
            'cursor' => ['type' => 'string', 'description' => 'next_cursor z předchozí stránky, se stejným query a status.'],
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn () => RoomCustomer::of($turn->subjectId));
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer, AssistantMode::Phone];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $given = array_filter($call->input, fn (mixed $value): bool => $value !== '');
        $cursor = is_string($given['cursor'] ?? null) ? $given['cursor'] : null;

        return CompanyContext::run($run->turn->companyId, function () use ($run, $given, $cursor): ToolOutcome {
            $customerId = RoomCustomer::of($run->turn->subjectId);
            if ($customerId === null) {
                return SourcedResult::of(self::NAME, ['jobs' => []]);
            }
            $jobs = app(CustomerJobs::class)->ofCustomer($customerId);
            $timezone = Company::current()->timezone;

            try {
                $query = RecordQuery::of(self::NAME, new FilterSchema([FilterSchema::PERSON => FilterSchema::reference('Zákazník místnosti.'), ...self::filters()]),
                    [...array_intersect_key($given, self::filters()), FilterSchema::PERSON => $customerId], limit: self::PAGE, cursor: $cursor);
                if (($status = $query->filter('status')) !== null) {
                    $jobs->whereIn('status', array_column($this->policy->openStatuses(), 'value'), not: $status === self::CLOSED);
                }
                $searched = is_string($text = $query->filter('query')) ? clone $jobs : null;
                if ($searched !== null) {
                    (new TextQuery($text))->apply($jobs, ['title', 'job_site_address']);
                }
                $page = $query->page($jobs, fn (Job $job): RecordRow => new RecordRow(new RecordAddress(self::NAME, $job->id), $job->title, job: [
                    ...CustomerJobs::facts($job),
                    // Rok patří k datu i v hovoru: mluvená podoba dne ho nemá a stará zakázka by zněla jako letošní.
                    'created_on' => $job->created_at === null ? null : (string) $timezone->localDate($job->created_at),
                ]));
            } catch (Rejection $rejection) {
                return ToolOutcome::error($rejection->getMessage());
            }

            return SourcedResult::of(self::NAME, [
                'jobs' => array_map(fn (RecordRow $row): ?array => $row->job, $page->items),
                ...($page->count > 0 ? [] : ($searched === null ? ['note' => self::NOTHING] : ['note' => self::NOT_FOUND, 'jobs_without_query' => $searched->count()])),
                ...($page->nextCursor === null ? [] : ['next_cursor' => $page->nextCursor]),
            ]);
        });
    }

    /** @return array<string, array<string, mixed>> filtry pro model */
    private static function filters(): array
    {
        return [
            'query' => ['type' => 'string', 'maxLength' => TextMatch::MAX_LENGTH, 'description' => 'Hledá část slova v názvu a adrese zakázky, háčky a velikost písmen nerozhodují. Název bývá v jiném pádě (Výměna kotle), stačí společný začátek slova (kot). Víc slov musí být všechna v názvu, nebo všechna v adrese. Bez něj všechny zakázky.'],
            'status' => FilterSchema::oneOf([self::OPEN, self::CLOSED], 'open jen otevřené, closed jen uzavřené. Bez něj obojí.'),
        ];
    }
}
