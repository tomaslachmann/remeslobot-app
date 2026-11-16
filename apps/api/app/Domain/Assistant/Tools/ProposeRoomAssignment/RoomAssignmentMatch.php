<?php

namespace App\Domain\Assistant\Tools\ProposeRoomAssignment;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Thinking;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;

/**
 * Kdo z lidí firmy píše do místnosti bez člověka (#478): samostatné volání modelu bez nástrojů, mimo
 * rozhovor se zákazníkem. Dostane, co o pisateli Bára ze zpráv ví (`clues`), a lidi firmy s otevřenými
 * zakázkami, jak je zná řemeslník; vrátí jednoho z nich, nebo nikoho, když shoda není přesvědčivá.
 * Porozumění je na modelu (ADR 0041), kód jen ověří, že vybral člověka z nabídky (enum ve schématu).
 *
 * Proč zvlášť: tah se zákazníkem jména ani zakázky jiných lidí nevidí, takže neznámý z odpovědi nic
 * z historie možného člověka nedostane (kritérium #478). Kandidáti jdou jen sem a výsledek čte jen
 * nástroj, který z něj založí kartu pro řemeslníka.
 *
 * Moje rozhodnutí (implementace #478): kandidátů je nejvýš {@see MAX_CANDIDATES}, od naposledy
 * založených; člověk bez jména a bez otevřené zakázky nemá podle čeho se shodovat a nabídnutý není.
 */
final readonly class RoomAssignmentMatch
{
    public const string PURPOSE = 'room_assignment_match';

    /** Odpověď modelu, když nikdo z nabídky přesvědčivě nesedí. */
    public const string NOBODY = 'nobody';

    public const int MAX_CANDIDATES = 100;

    /** Jedno ID; víc nikdy nepotřebuje. */
    private const int MAX_TOKENS = 100;

    private const string DESCRIPTION = 'ID člověka z people, kterého clues přesvědčivě popisují, jinak nobody.';

    public function __construct(private Model $model, private JobStatusPolicy $statuses) {}

    /**
     * Člověk, kterého `$clues` přesvědčivě popisují, nebo `null`. Firmu bez kandidátů model nevolá.
     *
     * @throws ModelFailed když volání selže nebo model neodpoví podle schématu
     */
    public function candidate(string $companyId, string $clues): ?Person
    {
        $people = CompanyContext::run($companyId, fn (): array => $this->candidates());
        if ($people === []) {
            return null;
        }
        $reply = CompanyContext::actingFor($companyId, fn () => $this->model->reply($this->prompt($clues, $people)));
        if ($reply->stopReason !== StopReason::EndTurn) {
            throw ModelFailed::because("Model kandidáta nedal (stop_reason {$reply->stopReason->value}).");
        }
        /** @var array{person: string} $answer */
        $answer = json_decode($reply->text(), true, flags: JSON_THROW_ON_ERROR);

        return $people[$answer['person']]['person'] ?? null;
    }

    /**
     * Lidé firmy, podle kterých jde pisatele poznat: jméno a otevřené zakázky (název, místo realizace).
     *
     * @return array<string, array{person: Person, facts: array{id: string, name: string|null, open_jobs: list<array{title: string, address: string|null}>}}>
     */
    private function candidates(): array
    {
        $people = Person::query()->orderByDesc('created_at')->orderByDesc('id')->limit(self::MAX_CANDIDATES)->get();
        $jobs = Job::query()->whereIn('customer_person_id', $people->modelKeys())
            ->whereIn('status', array_map(fn (JobStatus $status) => $status->value, $this->statuses->openStatuses()))
            ->orderBy('created_at')->orderBy('id')->get();
        $open = [];
        foreach ($jobs as $job) {
            $open[$job->customer_person_id][] = ['title' => $job->title, 'address' => $job->job_site_address];
        }
        $candidates = [];

        foreach ($people as $person) {
            if ($person->display_name !== null || isset($open[$person->id])) {
                $candidates[$person->id] = ['person' => $person, 'facts' => ['id' => $person->id, 'name' => $person->display_name, 'open_jobs' => $open[$person->id] ?? []]];
            }
        }

        return $candidates;
    }

    /**
     * @param  array<string, array{person: Person, facts: array<string, mixed>}>  $people
     */
    private function prompt(string $clues, array $people): Prompt
    {
        return new Prompt(
            system: (string) file_get_contents(__DIR__.'/instructions.md'),
            messages: [Message::user(json_encode(['clues' => $clues, 'people' => array_column($people, 'facts')], StrictSchema::JSON_FLAGS))],
            purpose: self::PURPOSE,
            maxTokens: self::MAX_TOKENS,
            outputSchema: new OutputSchema(self::PURPOSE, json_encode(StrictSchema::object([
                'person' => ['type' => 'string', 'enum' => [...array_map(strval(...), array_keys($people)), self::NOBODY], 'description' => self::DESCRIPTION],
            ]), StrictSchema::JSON_FLAGS)),
            // Stejná levná třída nastavení jako tah zákazníka, ze kterého se volá.
            effort: Effort::Low,
            thinking: Thinking::Off,
        );
    }
}
