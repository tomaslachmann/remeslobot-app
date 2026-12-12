<?php

namespace App\Domain\Assistant\Tools\CreateJob;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\EnquiryBrief\EnquiryBriefWrite;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\SaveJobAddress\GeocodedJobSite;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;

/**
 * Zakázka z věty řemeslníka `create_job(person_id, title, about, open, address, status, side, separate_job)` (#1573, story #55
 * UC-2): „Novák volal, chce koupelnu, Lipová 12“ a Bára zakázku založí rovnou, bez karty; zákazníkovi nic neodchází.
 * Zakládá ji tatáž akce jako poptávku ({@see CreateJob}, třída rizika volná za uživatele), ruční zdroj, takže se
 * nepočítá do stropu poptávek zákazníka (#235). Starou rozdělanou zakázku převede i v jiném otevřeném stavu
 * (N-US4, {@see JobStatusPolicy::allowsInitial()}: uživatel firmy smí kterýkoli stav).
 *
 * Adresu ukládá stejnou cestou jako `save_job_address` ({@see GeocodedJobSite}): neověřenou, s nabídkou z mapy.
 * Místo z nabídky potvrdí řemeslník opravou adresy (`update_job`, #1575); do té doby zůstane neověřená. Zápis poptávky jde
 * společným {@see EnquiryBriefWrite} a stranu zápisu volí Bára stejným polem `side` jako u `update_job_brief` (bez něj zápis firmy). Adresa i zápis mají vlastní klíč odvozený z klíče volání, obnovený tah je přehraje.
 *
 * Zákazníka posílá model jako `person_id` z hledání ({@see PersonTargets::byId()}); člověka nezakládá.
 * TODO(#1563): nového člověka z věty založí story Lidé a kontakty. Otevřená zakázka téhož člověka bez `separate_job`
 * nic nezaloží a vrátí se modelu (sdílené pravidlo {@see CustomerJobs::blockingNewWork()}, #1188). Obnovené volání,
 * které zakázku pod svým klíčem už založilo, ji přehraje, místo aby ji našlo jako otevřenou.
 *
 * Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`).
 */
final readonly class CreateJobTool implements TurnTool
{
    public const string NAME = 'create_job';

    public const string NO_PERSON = 'Nic se nezaložilo: takový člověk mezi lidmi firmy není, nebo to ID nepochází z výsledku nástroje. '
        .'Najdi ho přes search_records (kinds people) a pošli jeho person_id; když tam není, řekni řemeslníkovi, že ho nejdřív musí mít v kontaktech.';

    public const string EXISTING = 'Nic se nezaložilo: zákazník už má otevřenou zakázku: %s. Když řemeslník mluví o ní, pokračuj s jejím id. '
        .'Jen když je to jiná práce, zavolej create_job znovu se separate_job: true; když to z jeho slov nepoznáš, zeptej se ho.';

    public const string CREATED = 'Zakázka je založená (job_id %s, stav %s). Zákazníkovi nic neodešlo. Řekni řemeslníkovi, co jsi založila.';

    public const string ADDRESS_SAVED = 'Adresa je u ní uložená, zatím neověřená.';

    private const string DESCRIPTION = 'Založí zakázku, o které ti řemeslník řekne: novou poptávku, nebo starou rozdělanou zakázku, kterou si převádí. '
        .'Se zápisem a adresou, zákazníkovi nic neodchází. '
        .'Zákazníka najdi přes search_records (kinds people) a pošli jeho person_id; když je jich víc, zeptej se, kterého myslí; když tam není, nic nezakládej a řekni mu to. '
        .'Má-li zákazník otevřenou zakázku, nic nezaloží a vrátí ji. Jinou práci téhož zákazníka založíš se separate_job: true.';

    public function __construct(private Actions $actions, private CustomerJobs $jobs, private JobStatusPolicy $statuses) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $text = fn (string $description, int $max) => ['type' => 'string', 'maxLength' => $max, 'description' => $description];

        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'person_id' => ['type' => 'string', 'description' => 'ID nebo adresa people/… zákazníka z search_records nebo get_record.'],
                'title' => $text('Krátký název práce.', 255),
                'about' => $text('O co jde: co zákazník chce a co se o tom ví, stručně.', KeepEnquiryBrief::MAX_LENGTH),
                'open' => $text('Co je otevřené: co se ještě neví, na co se čeká a na kom. Prázdné, když nic.', KeepEnquiryBrief::MAX_LENGTH),
                'address' => ['type' => ['string', 'null'], 'maxLength' => SetJobSite::MAX_ADDRESS_LENGTH, 'description' => 'Adresa místa práce, jak ji řekl; null, když ji neřekl.'],
                'status' => ['type' => 'string', 'enum' => $this->openStatuses(), 'description' => 'Jen u staré rozdělané zakázky: stav, ve kterém je (quoted = nabídka poslaná, agreed = domluveno, in_progress = probíhá). U nové poptávky vynech.'],
                'side' => EnquiryBriefWrite::sideProperty(),
                'separate_job' => ['type' => 'boolean', 'description' => 'true jen když zákazník už má otevřenou zakázku a tohle je jiná práce; jinak false.'],
            ],
            'required' => ['person_id', 'title', 'about', 'open', 'separate_job'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika je typ akce (ADR 0041): volná za uživatele (`FreeForUser`), bez karty i povolení oblasti. */
    public function riskType(): string
    {
        return CreateJob::class;
    }

    /**
     * Zákazník nové zakázky: člověk načtený ve firmě tahu z `person_id` ({@see PersonTargets::byId()}). Rozhovor
     * s řemeslníkem zákazníka tahu nemá a rozsah určí nástroj (`TurnScope::byTool()`), akce ho pak ověří proti
     * načtenému člověku. Mimo svůj režim nástroj nikoho netvrdí: v rozhovoru se zákazníkem by argument modelu
     * určoval zákazníka (`ToolRoomFromTurnTest`).
     */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return in_array($turn->mode, $this->modes(), true)
            ? CompanyContext::run($turn->companyId, fn (): ?string => PersonTargets::byId($call)?->id)
            : null;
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
        $personId = $this->person($call, $run->turn);
        if ($personId === null) {
            return ToolOutcome::error(self::NO_PERSON);
        }
        // Stav mimo otevřené odmítne už brána podle výčtu ve schématu.
        $status = is_string($call->input['status'] ?? null) ? JobStatus::tryFrom($call->input['status']) : null;
        $key = $run->idempotencyKey;
        $earlier = $this->actions->completed($run->actor(), CreateJob::class, $key) !== null;
        $separate = $earlier || ($call->input['separate_job'] ?? false) === true;
        $existing = CompanyContext::run($run->turn->companyId, fn (): array => $this->jobs->forTradesman()->blockingNewWork($personId, $separate));
        if ($existing !== []) {
            return new ToolOutcome(sprintf(self::EXISTING, json_encode($existing, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
        }
        $title = TradesmanProfile::clean(is_string($call->input['title'] ?? null) ? $call->input['title'] : null) ?? '';
        $created = $this->actions->run($run->actor(), new CreateJob($personId, $title, status: $status), $key);
        $jobId = $created->data['job_id'] ?? null;
        if (! $created->ok() || ! is_string($jobId)) {
            return ToolOutcome::fromAction($created, "Zakázka se nezaložila: {$created->reason}");
        }
        $texts = [sprintf(self::CREATED, $jobId, ($status ?? $this->statuses->initialStatus())->value), $this->site($call, $run, $jobId)];
        $texts[] = EnquiryBriefWrite::run($call, new ToolRun($run->turn, TurnKey::brief($key), $run->actor()), $jobId, EnquiryBriefWrite::sideOf($call))->text;

        return new ToolOutcome(implode(' ', array_filter($texts)), false, $created->invocationId);
    }

    /** Adresa k založené zakázce, když ji řemeslník řekl: text pro model, nebo `''` bez adresy. */
    private function site(ToolCall $call, ToolRun $run, string $jobId): string
    {
        $address = $call->input['address'] ?? null;
        if (! is_string($address) || trim($address) === '') {
            return '';
        }
        $result = GeocodedJobSite::save(new ToolRun($run->turn, TurnKey::jobSite($run->idempotencyKey), $run->actor()), $jobId, trim($address))->result;

        return $result->ok() ? self::ADDRESS_SAVED : "Adresa se neuložila: {$result->reason}";
    }

    /** @return list<string> */
    private function openStatuses(): array
    {
        return array_map(fn (JobStatus $status) => $status->value, $this->statuses->openStatuses());
    }
}
