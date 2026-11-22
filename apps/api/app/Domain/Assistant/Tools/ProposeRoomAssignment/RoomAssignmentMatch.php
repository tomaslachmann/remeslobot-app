<?php

namespace App\Domain\Assistant\Tools\ProposeRoomAssignment;

use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\StopReason;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use UnexpectedValueException;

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
 * Moje rozhodnutí (implementace #478): kandidátů je nejvýš {@see MAX_CANDIDATES}. Člověk bez jména a bez otevřené
 * zakázky nemá podle čeho se shodovat a nabídnutý není; filtruje se v dotazu před limitem, ať anonymní relace
 * výlohy nevytlačí lidi, které řemeslník zná (review #1116 S3). Přednost mají lidé s otevřenou zakázkou, zbytek
 * doplní lidé se jménem od naposledy založených.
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

    public function __construct(private Model $model, private JobStatusPolicy $statuses, private TurnModes $modes) {}

    /**
     * Člověk, kterého `$clues` přesvědčivě popisují, nebo `null`. Firmu bez kandidátů model nevolá.
     *
     * @throws ModelFailed když volání selže
     * @throws UnexpectedValueException když model neodpověděl podle schématu (useknutá, odmítnutá odpověď)
     */
    public function candidate(string $companyId, string $clues): ?Person
    {
        $people = CompanyContext::run($companyId, fn (): array => $this->candidates());
        if ($people === []) {
            return null;
        }
        $reply = CompanyContext::actingFor($companyId, fn (): Reply => $this->model->reply($this->prompt($clues, $people)));
        if ($reply->stopReason !== StopReason::EndTurn) {
            throw new UnexpectedValueException("Model kandidáta nedal (stop_reason {$reply->stopReason->value}).");
        }
        $answer = $reply->outputObject();

        return is_string($answer['person'] ?? null) ? ($people[$answer['person']]['person'] ?? null) : null;
    }

    /**
     * Lidé firmy, podle kterých jde pisatele poznat: jméno a otevřené zakázky (název, místo realizace).
     *
     * @return array<string, array{person: Person, facts: array{id: string, name: string|null, open_jobs: list<array{title: string, address: string|null}>}}>
     */
    private function candidates(): array
    {
        $openJobs = Job::query()->whereNotNull('customer_person_id')
            ->whereIn('status', array_map(fn (JobStatus $status) => $status->value, $this->statuses->openStatuses()));
        // Sloučený člověk kandidátem není: jeho záznam je jen přesměrování (#1113).
        $withJobs = PersonMerge::withoutMerged(Person::query())->whereIn('id', (clone $openJobs)->select('customer_person_id'))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::MAX_CANDIDATES)->get();
        $named = PersonMerge::withoutMerged(Person::query())->whereNotNull('display_name')->whereNotIn('id', $withJobs->modelKeys())
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::MAX_CANDIDATES - $withJobs->count())->get();
        $open = [];
        foreach ($openJobs->whereIn('customer_person_id', $withJobs->modelKeys())->orderBy('created_at')->orderBy('id')->get() as $job) {
            $open[$job->customer_person_id][] = ['title' => $job->title, 'address' => $job->job_site_address];
        }
        $candidates = [];
        foreach ($withJobs->concat($named) as $person) {
            $candidates[$person->id] = ['person' => $person, 'facts' => ['id' => $person->id, 'name' => $person->display_name, 'open_jobs' => $open[$person->id] ?? []]];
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
            // Levná třída jako kontrola tvrzení: jen vybírá z nabídky.
            effort: $this->modes->sideCallEffort(),
            thinking: $this->modes->sideCallThinking(),
        );
    }
}
