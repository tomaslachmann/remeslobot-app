<?php

namespace App\Domain\Assistant\Tools\DraftHandoverProtocol;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\Outcome\ToolHandover;
use App\Domain\Assistant\Tools\OwnWording;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Conversation\Blocks\HandoverProtocol\HandoverProtocolBlock;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\EditHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;

/**
 * Předávací protokol z věty řemeslníka `draft_handover_protocol(job_id, work, reservations, photo_file_ids)` (#1578,
 * story #55 UC-8): „u Nováka hotovo, udělej protokol“, „výhrada: chybí lišta v předsíni“. Nástroj na entitu: založí
 * nepodepsaný protokol zakázky ({@see DraftHandoverProtocol}), a když ho zakázka už má, upraví ho
 * ({@see EditHandoverProtocol}, verzi čte kód). Zakázka má nejvýš jeden nepodepsaný protokol, takže model posílá jen
 * `job_id`. Popis práce složí model; bez něj nástroj vrátí podklady ({@see HandoverSources}: zápis a přijatá nabídka),
 * a když žádné nejsou, Bára se zeptá, co se dělalo. Kód text nečte ani neskládá (ADR 0041). Podepsaný protokol se
 * nemění: podklady i nový protokol ho uvedou jako fakt (`signed_protocol`) a o dalším rozhodne řemeslník, ne kód.
 *
 * Dělá rovnou, bez karty: protokol nic neposílá a jde upravit (akce jsou volné za uživatele, zákazník nikdy; výchozí
 * dohodu proto nemá, stejně jako `draft_quote`). Podepíše ho jen zákazník prstem na telefonu řemeslníka (#1951, #280);
 * Bára protokol nepodepíše ani nepošle. Výsledek s protokolem nese blok {@see HandoverProtocolBlock}, ze kterého
 * řemeslník obrazovku podpisu otevře ťuknutím.
 * Fotky jsou `file_id` z rozhovoru; TODO(#940): fotky zakázky, až je detail zakázky ponese.
 *
 * Schéma není strict: strict nástroje režimu řemeslníka hlídá rozpočet schémat ({@see SchemaBudget}), vstup ověří kód
 * a akce ({@see HandoverContent::checked()}). Jen režim řemeslníka (zákazník protokol nezakládá, `ToolModeSidesTest`).
 *
 * Popis práce a výhrady napsala Bára sama ({@see OwnWording}, #1717): volání částku v odpovědi nedokládá, v tahu zápisu ani později.
 */
final readonly class DraftHandoverProtocolTool implements OwnWording
{
    public const string NAME = 'draft_handover_protocol';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string UNKNOWN_JOB = 'Protokol nevznikl: '.JobPerson::NOT_FOUND;

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SOURCES = 'Protokol zatím nevznikl, chybí popis předané práce. Slož ho z podkladů výše a z toho, co řekl řemeslník, a pošli draft_handover_protocol znovu s work a s ním i výhrady a fotky, které už máš. '
        .'Co v podkladech ani v jeho slovech není, nedomýšlej; když nevíš, co se dělalo, zeptej se ho.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_SOURCES = 'Protokol nevznikl: chybí popis předané práce a zakázka nemá zápis ani přijatou nabídku. Zeptej se řemeslníka, co se dělalo, a pak pošli draft_handover_protocol s work.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SIGNED = 'Zakázka už má podepsaný protokol (signed_protocol) a ten se nemění. Nový vznikne, jen když řemeslník chce další, třeba na vícepráce; '
        .'jestli to z jeho slov není jasné, zeptej se ho, než ho připravíš.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string BESIDE_SIGNED = 'Zakázka má i dřívější podepsaný protokol (signed_protocol); ten zůstává beze změny a tenhle je další vedle něj. Řekni to řemeslníkovi.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string DRAFTED = 'Protokol je připravený a čeká na podpis zákazníka; zákazníkovi nic neodešlo. '
        .'Řekni řemeslníkovi stručně, co v něm je, a že ho zákazník podepíše prstem na jeho telefonu. Ty ho nepodepisuješ ani neposíláš.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string EDITED = 'Protokol je upravený a dál čeká na podpis zákazníka; zákazníkovi nic neodešlo. Řekni řemeslníkovi, co se změnilo.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string UNCHANGED = 'Protokol už takhle vypadá, nic se nezměnilo.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOTHING = 'Nic se nezměnilo: protokol zakázky už je rozpracovaný a výše je, jak teď vypadá. Pošli work, reservations nebo photo_file_ids, které se mají změnit.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string CONFLICT = 'Protokol se nezměnil: mezitím ho změnil někdo jiný. Zavolej draft_handover_protocol s null ve work, reservations i photo_file_ids, ukáže ti, jak vypadá teď, a rozhodni podle toho.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_DRAFTED = 'Protokol nevznikl: %s';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_EDITED = 'Protokol se nezměnil: %s';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Připraví předávací protokol zakázky k podpisu zákazníka, nebo ho upraví, dokud není podepsaný. '
        .'Zákazníkovi nic neodejde; protokol nepodepisuješ ani neposíláš, podepíše ho zákazník prstem na telefonu řemeslníka. '
        .'Zakázku najdi přes search_records nebo get_record a pošli její job_id; rozpracovaný protokol zakázky nástroj najde sám. '
        .'work je popis předané práce: slož ho ze zápisu zakázky, z položek přijaté nabídky a z toho, co řekl řemeslník. '
        .'Když podklady nemáš, pošli work null a nástroj ti je ukáže; když žádné nejsou, zeptej se řemeslníka, co se dělalo. '
        .'reservations jsou výhrady k předání, jak je řekl řemeslník; posílej je celé i s dřívějšími, prázdný text je smaže. '
        .'photo_file_ids jsou file_id fotek z rozhovoru, které mají být v protokolu; seznam nahradí dosavadní fotky. '
        .'U úpravy pošli null u všeho, co se nemění. Podepsaný protokol se už nemění; když ho zakázka má, výsledek to řekne. Když protokol nejde připravit, výsledek řekne proč; řekni to řemeslníkovi lidsky.';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $text = fn (string $description) => ['type' => ['string', 'null'], 'maxLength' => HandoverContent::MAX_TEXT, 'description' => $description];

        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'job_id' => ['type' => 'string', 'description' => 'ID nebo adresa jobs/… zakázky z search_records nebo get_record.'],
                'work' => $text('Popis předané práce celý; null, když ho nemáš (ukážou se podklady), nebo u úpravy beze změny.'),
                'reservations' => $text('Všechny výhrady k předání; prázdný text je smaže; null, když žádné nejsou nebo se nemění.'),
                'photo_file_ids' => [
                    'type' => ['array', 'null'], 'maxItems' => HandoverContent::MAX_PHOTOS, 'items' => ['type' => 'string'],
                    'description' => 'Všechny fotky protokolu (file_id z rozhovoru) v pořadí; null, když se nemění.',
                ],
            ],
            'required' => ['job_id', 'work', 'reservations', 'photo_file_ids'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Třída rizika je založení protokolu; úprava má stejnou (volná za uživatele, zákazník nikdy). */
    public function riskType(): string
    {
        return DraftHandoverProtocol::class;
    }

    /** Zákazník zakázky z `job_id`; místnost tah řemeslníka nemá. */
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

    /**
     * Založený nebo upravený protokol, podklady k popisu práce, nebo proč nevznikl. Obnovený tah se nejdřív podívá, jestli
     * zápis pod klíčem volání už proběhl, a řekne totéž jako původní tah.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $company = $run->turn->companyId;
        foreach ([DraftHandoverProtocol::class, EditHandoverProtocol::class] as $type) {
            $done = $this->actions->completed($run->actor(), $type, $run->idempotencyKey);
            if ($done !== null) {
                return CompanyContext::run($company, fn () => $this->outcome($done, $type === DraftHandoverProtocol::class));
            }
        }
        $jobId = JobPerson::knownJobId($call, $run->turn);
        if ($jobId === null) {
            return ToolOutcome::error(self::UNKNOWN_JOB);
        }
        $work = self::text($call->input['work'] ?? null);
        $reservations = is_string($call->input['reservations'] ?? null) ? $call->input['reservations'] : null;
        $photos = self::photos($call->input['photo_file_ids'] ?? null);
        $protocol = CompanyContext::run($company, fn (): ?HandoverProtocol => HandoverProtocol::query()->where('job_id', $jobId)->whereNull('signed_at')->first());
        if ($protocol === null) {
            if ($work === null) {
                return CompanyContext::run($company, fn () => self::sources($jobId));
            }
            $result = $this->actions->run($run->actor(), new DraftHandoverProtocol($jobId, new HandoverContent($work, $reservations, $photos ?? [])), $run->idempotencyKey);

            return CompanyContext::run($company, fn () => $this->outcome($result, true));
        }
        if ($work === null && $reservations === null && $photos === null) {
            return CompanyContext::run($company, fn () => new ToolOutcome(self::described($protocol, self::NOTHING), handover: new ToolHandover(block: self::block($protocol))));
        }
        $edit = new EditHandoverProtocol($protocol->id, $protocol->version, $work, $reservations, $photos);
        $result = $this->actions->run($run->actor(), $edit, $run->idempotencyKey);

        return CompanyContext::run($company, fn () => $this->outcome($result, false));
    }

    /** Výsledek akce pro model: protokol, jak teď je, s větou, co se stalo, nebo důvod odmítnutí. */
    private function outcome(Result $result, bool $drafted): ToolOutcome
    {
        if ($result->outcome === Outcome::Conflict) {
            return ToolOutcome::fromAction($result, self::CONFLICT);
        }
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, sprintf($drafted ? self::NOT_DRAFTED : self::NOT_EDITED, (string) $result->reason));
        }
        $id = $result->data['protocol_id'] ?? null;
        $protocol = is_string($id) ? HandoverProtocol::query()->find($id) : null;
        $job = $result->data['job_id'] ?? null;
        $signed = $drafted && is_string($job) ? HandoverSources::signed($job, except: is_string($id) ? $id : null) : null;
        $text = match (true) {
            $drafted => $signed === null ? self::DRAFTED : self::DRAFTED.' '.self::BESIDE_SIGNED,
            ($result->data['unchanged'] ?? false) === true => self::UNCHANGED,
            default => self::EDITED,
        };
        $outcome = new ToolOutcome(
            $protocol === null ? $text : self::described($protocol, $text, $signed),
            actionInvocationId: $result->invocationId,
            handover: new ToolHandover(block: $protocol === null ? null : self::block($protocol)),
        );

        return is_string($job) ? $outcome->touching(new RecordAddress(JobsRecordKind::NAME, $job)) : $outcome;
    }

    /**
     * Protokol jako data se zdrojem a pod ním věta pro model; s dřívějším podepsaným protokolem zakázky, je-li.
     *
     * @param  array{protocol_id: string, signed_at: string}|null  $signed
     */
    private static function described(HandoverProtocol $protocol, string $text, ?array $signed = null): string
    {
        $listed = SourcedResult::of(self::NAME, [
            'protocol_id' => $protocol->id,
            'job_id' => $protocol->job_id,
            'work' => $protocol->work,
            'reservations' => $protocol->reservations,
            'photo_file_ids' => $protocol->photoFileIds(),
            'signed' => $protocol->signed_at !== null,
            ...($signed === null ? [] : ['signed_protocol' => $signed]),
        ]);

        return $listed->text."\n\n".$text;
    }

    /** Karta protokolu v rozhovoru, odkud řemeslník otevře podpis. */
    private static function block(HandoverProtocol $protocol): Block
    {
        return new Block(HandoverProtocolBlock::NAME, [
            'protocol_id' => $protocol->id,
            'job' => Job::query()->findOrFail($protocol->job_id)->title,
        ]);
    }

    /**
     * Podklady k popisu práce, nebo rada zeptat se řemeslníka, když zakázka žádné nemá; s podepsaným protokolem zakázky
     * jako faktem. Ztracená nebo zrušená zakázka podklady nedostane, jen důvod, proč protokol nevznikne.
     */
    private static function sources(string $jobId): ToolOutcome
    {
        $closed = DraftHandoverProtocol::closedJob(Job::query()->findOrFail($jobId));
        if ($closed !== null) {
            return ToolOutcome::error(sprintf(self::NOT_DRAFTED, $closed->getMessage()));
        }
        $sources = HandoverSources::of($jobId);
        $signed = HandoverSources::signed($jobId);
        if ($signed === null) {
            return $sources === null ? ToolOutcome::error(self::NO_SOURCES)
                : new ToolOutcome(SourcedResult::of(HandoverSources::SOURCE, $sources)->text."\n\n".self::SOURCES);
        }
        $text = ($sources === null ? self::NO_SOURCES : self::SOURCES).' '.self::SIGNED;

        return new ToolOutcome(SourcedResult::of(HandoverSources::SOURCE, [...($sources ?? []), 'signed_protocol' => $signed])->text."\n\n".$text);
    }

    /** Neprázdný text z argumentu modelu, jinak `null`. */
    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Seznam `file_id` z argumentu modelu; `null`, když model fotky neposlal. Neznámé ID odmítne akce.
     *
     * @return list<string>|null
     */
    private static function photos(mixed $value): ?array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : null;
    }
}
