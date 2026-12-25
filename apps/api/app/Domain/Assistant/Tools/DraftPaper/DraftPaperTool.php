<?php

namespace App\Domain\Assistant\Tools\DraftPaper;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Outcome\ToolHandover;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobOrCustomer;
use App\Domain\Assistant\Tools\OwnWording;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Conversation\Blocks\PaperCard;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Jobs\Job;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Content\Blocks\PaperBlockType;
use App\Domain\Papers\Content\Blocks\PaperBlockTypes;
use App\Domain\Papers\Content\PaperContent;
use App\Domain\Papers\Paper;
use App\Domain\Papers\Papers;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Dokument z věty řemeslníka `draft_paper(paper_id, job_id, name, person_id, title, blocks, signers, format)` (#2286, story
 * #2282, CONTEXT: Dokument): „napiš Novákovi záruční list“, „přepiš druhý odstavec“. Nástroj na entitu: bez `paper_id`
 * dokument založí ({@see CreatePaper}) u zakázky, nebo na člověka ({@see JobOrCustomer}), s ním zapíše další verzi
 * ({@see EditPaper}, verzi čte kód). Běží bez karty, protože nic neodesílá.
 *
 * Text píše model jako bloky; kód mu nerozumí a neskládá ho (ADR 0041), druhy bloků a jejich sloty jdou do popisu
 * z registru {@see PaperBlockTypes}. Úprava posílá seznam bloků celý, ale blok, který se nemění, jen jako `id`: jeho
 * obsah opíše kód ({@see blocks()}); vynechané bloky vyjmenuje {@see DroppedBlocks}. Výsledek je týž záznam, jaký dává
 * `get_record` (`papers/…`), a nese kartu {@see PaperCard}, pod kterou řemeslník otevře PDF.
 * Schéma není strict: strict nástroje režimu hlídá {@see SchemaBudget}, vstup ověří akce ({@see PaperContent::checked()}).
 * Výsledek je text dokumentu, který napsala Bára sama ({@see OwnWording}, #1717): částku v odpovědi nedokládá, ani v dalších tazích.
 * Kdyby v mobilu šel dokument upravit, verzi musí poslat Bára. Zákazníkovi ho pošle `write_customer` (#2288).
 */
final readonly class DraftPaperTool implements OwnWording
{
    public const string NAME = 'draft_paper';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_PAPER = 'Dokument se nezměnil: takový ve firmě nenajdu. Najdi ho přes search_records (kinds papers) a pošli jeho paper_id; nový dokument založíš s paper_id null.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_OWNER = 'Dokument nevznikl: nevím, komu patří. Pošli job_id zakázky, nebo jméno zákazníka v name; když to z rozhovoru nevíš, zeptej se řemeslníka.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string AFTER_CANDIDATES = 'Dokument nevznikl. Pošli draft_paper znovu s person_id člověka, kterého řemeslník myslí; když to z jeho slov není jasné, zeptej se ho.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_CONTENT = 'Dokument nevznikl: nový dokument potřebuje title i blocks. Co v něm má být a z rozhovoru ani ze záznamů to nevíš, na to se zeptej řemeslníka.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOTHING = 'Nic se nezměnilo: výše je, jak dokument teď vypadá. Pošli title, blocks nebo signers, které se mají změnit.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string DRAFTED = 'Dokument je uložený, zákazníkovi nic neodešlo. Řekni řemeslníkovi stručně, co v něm je.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string EDITED = 'Dokument je upravený, zákazníkovi nic neodešlo. Řekni řemeslníkovi, co se změnilo.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string UNCHANGED = 'Dokument už takhle vypadá, nic se nezměnilo.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string CONFLICT = 'Dokument se nezměnil: mezitím ho změnil někdo jiný. Přečti si ho znovu přes get_record a rozhodni podle toho.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_DRAFTED = 'Dokument nevznikl: %s';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_EDITED = 'Dokument se nezměnil: %s';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string PHOTOS = ' Jde o fotky: %s.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Napíše dokument firmy pro zákazníka (záruční list, smlouva, dopis, soupis v tabulce), nebo ho upraví. Uloží ho rovnou, zákazníkovi nic neodejde. '
        .'Nabídku, fakturu, dobropis ani předávací protokol tímhle nepiš, mají vlastní nástroje. '
        .'Nový dokument: paper_id null, job_id zakázky, které se týká, jinak zákazník v name nebo person_id, a k tomu title a blocks. '
        .'Úprava: paper_id a jen to, co se mění, ostatní null. V blocks pošli vždy všechny bloky v pořadí: blok, který zůstává beze změny, jen jako id, změněný s id, type a slots, nový bez id. Blok, který nepošleš, z dokumentu zmizí. '
        .PaperPdfRetry::ASK
        .'Bloky a jejich id má výsledek tohoto nástroje a get_record s adresou papers/…. '
        .'Když má být dokument jako nějaký dřívější, najdi ho přes search_records (kinds papers), přečti ho přes get_record a napiš nový podle něj s údaji nového zákazníka; id bloků z něj neopisuj. '
        .'Piš jen to, co řekl řemeslník nebo co je v záznamech; když údaj chybí (délka záruky, cena, datum), zeptej se ho a nic si nedomýšlej. '
        .'Hlavičku firmy, údaje zákazníka ani místo na podpis do bloků nepiš. '
        .'PDF dokumentu vzniká samo a řemeslník si ho otevře tady v rozhovoru. '.PaperFileOrder::ASK
        .'Zákazníkovi dokument pošleš přes write_customer s paper_id, když to řemeslník chce. Udělat z něj Excel zatím nejde; když ho chce, řekni mu to na rovinu. Po každém úspěšném draft_paper má řemeslník dokument před sebou tady v rozhovoru; hotový mu ukážeš voláním jen s paper_id.';

    public function __construct(private Actions $actions, private PaperBlockTypes $types, private RecordKinds $records, private PaperCard $cards, private PaperFileOrder $files) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $nullable = fn (string $description): array => ['type' => ['string', 'null'], 'description' => $description];
        $slots = implode('; ', array_map(fn (PaperBlockType $type): string => $type->name().': '.trim($type->schema()), $this->types->all()));

        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'paper_id' => $nullable('ID nebo adresa papers/… upravovaného dokumentu; null u nového.'),
                'job_id' => $nullable('ID nebo adresa jobs/… zakázky nového dokumentu; null, když se zakázky netýká nebo upravuješ.'),
                'name' => $nullable('Jméno zákazníka v 1. pádě, když job_id ani paper_id nemáš; jinak null.'),
                'person_id' => $nullable('ID nebo adresa people/… zákazníka z předchozího výsledku, místo jména; jinak null.'),
                'title' => ['type' => ['string', 'null'], 'maxLength' => PaperContent::MAX_TITLE, 'description' => 'Název dokumentu, třeba Záruční list; u úpravy null, když se nemění.'],
                'blocks' => [
                    'type' => ['array', 'null'], 'maxItems' => PaperContent::MAX_BLOCKS,
                    'description' => 'Všechny bloky dokumentu v pořadí; u úpravy null, když se nemění žádný.',
                    'items' => ['type' => 'object', 'properties' => [
                        'id' => $nullable('ID bloku, který už dokument má; u nového bloku ho vynech.'),
                        'type' => ['type' => ['string', 'null'], 'enum' => [...$this->types->names(), null], 'description' => 'Druh bloku; u bloku beze změny ho vynech.'],
                        'slots' => ['type' => ['object', 'null'], 'description' => "Obsah bloku podle druhu, u bloku beze změny ho vynech. Tvary: {$slots}. Fotky jsou file_id z rozhovoru."],
                    ]],
                ],
                'signers' => [
                    'type' => ['array', 'null'], 'items' => ['type' => 'string', 'enum' => PaperContent::SIGNERS],
                    'description' => 'Kdo má dokument podepsat: company firma, customer zákazník; prázdný seznam nikdo. null, když o podpisu nebyla řeč nebo se nemění.',
                ],
                'format' => $this->files->field(),
            ],
            'required' => ['paper_id', 'job_id', 'name', 'person_id', 'title', 'blocks', 'signers', 'format'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Třída rizika je založení dokumentu; úprava má stejnou (volná za uživatele, zákazník nikdy). */
    public function riskType(): string
    {
        return CreatePaper::class;
    }

    /** Zákazník upravovaného dokumentu, jinak zákazník zakázky z `job_id` nebo jistě určený člověk; místnost tah řemeslníka nemá. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return self::given($call, 'paper_id') === null
            ? JobOrCustomer::customerOf($call, $turn)
            : CompanyContext::run($turn->companyId, fn (): ?string => self::paper($call)?->customer()?->id);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    /** Založí nebo upraví; obnovený tah se nejdřív podívá, jestli zápis pod klíčem volání už proběhl, a řekne totéž. */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $company = $run->turn->companyId;
        foreach ([CreatePaper::class, EditPaper::class] as $type) {
            $done = $this->actions->completed($run->actor(), $type, $run->idempotencyKey);
            if ($done !== null) {
                return CompanyContext::run($company, fn () => $this->outcome($done, $type === CreatePaper::class, $call, $run));
            }
        }
        $command = CompanyContext::run($company, fn () => self::given($call, 'paper_id') === null ? self::create($call, $run) : $this->edit($call, $run));
        if ($command instanceof ToolOutcome) {
            return $command;
        }
        $result = $this->actions->run($run->actor(), $command, $run->idempotencyKey);

        return CompanyContext::run($company, fn () => $this->outcome($result, $command instanceof CreatePaper, $call, $run));
    }

    /** Příkaz založení, nebo rada modelu: chybí obsah, nebo není jasné, komu dokument patří. */
    private static function create(ToolCall $call, ToolRun $run): CreatePaper|ToolOutcome
    {
        $owner = JobOrCustomer::of($call, $run->turn, self::NAME, self::NO_OWNER, self::AFTER_CANDIDATES);
        if ($owner instanceof ToolOutcome) {
            return $owner;
        }
        $title = self::given($call, 'title');
        $blocks = self::blocks($call, null);
        if ($title === null || $blocks === null || $blocks === []) {
            return ToolOutcome::error(self::NO_CONTENT);
        }

        return new CreatePaper($owner instanceof Job ? $owner->id : null, $owner instanceof Job ? null : $owner->id, $title, $blocks, self::signers($call) ?? []);
    }

    /** Příkaz úpravy s verzí, kterou má dokument teď; bez změny ukáže, jak dokument vypadá. */
    private function edit(ToolCall $call, ToolRun $run): EditPaper|ToolOutcome
    {
        $paper = self::paper($call);
        if ($paper === null) {
            return ToolOutcome::error(self::NO_PAPER);
        }
        $title = self::given($call, 'title');
        $blocks = self::blocks($call, $paper);
        $signers = self::signers($call);

        return $title === null && $blocks === null && $signers === null
            ? $this->described($paper->id, PaperPdfRetry::after($this->files->wanted($call) === null ? self::NOTHING : self::UNCHANGED, $paper->id, $run), $call, $run)
            : new EditPaper($paper->id, $paper->version, $title, $blocks, $signers);
    }

    /** Výsledek akce pro model: dokument, jak teď je, s větou, co se stalo, nebo důvod odmítnutí. */
    private function outcome(Result $result, bool $created, ToolCall $call, ToolRun $run): ToolOutcome
    {
        if ($result->outcome === Outcome::Conflict) {
            return ToolOutcome::fromAction($result, self::CONFLICT); // jen úprava, založení verzi nečeká
        }
        if (! $result->ok()) {
            $photos = is_array($result->data['photo_file_ids'] ?? null) ? array_filter($result->data['photo_file_ids'], is_string(...)) : [];

            return ToolOutcome::fromAction($result, sprintf($created ? self::NOT_DRAFTED : self::NOT_EDITED, (string) $result->reason).($photos === [] ? '' : sprintf(self::PHOTOS, implode(', ', $photos))));
        }
        $id = is_string($result->data['paper_id'] ?? null) ? $result->data['paper_id'] : '';
        $text = match (true) {
            $created => self::DRAFTED,
            ($result->data['unchanged'] ?? false) === true => PaperPdfRetry::after(self::UNCHANGED, $id, $run),
            default => self::EDITED.DroppedBlocks::sentence($result),
        };

        return $this->described($id, $text, $call, $run, $result->invocationId);
    }

    /** Dokument jako záznam šuplíku se zdrojem a pod ním věta pro model; výsledek se týká i jeho zakázky nebo zákazníka. */
    private function described(string $paperId, string $text, ToolCall $call, ToolRun $run, ?string $invocationId = null): ToolOutcome
    {
        $address = new RecordAddress(Papers::RECORD_KIND, $paperId);
        try {
            $record = $this->records->readForModel($address->toString(), $run->actor());
            $owner = $record['job'] ?? $record['customer'] ?? null;
            $touched = is_string($owner) ? [$address, RecordAddress::parse($owner)] : [$address];
        } catch (Rejection $rejection) {
            throw new LogicException('Uložený dokument nejde přečíst jako záznam.', previous: $rejection);
        }
        $body = $record === null ? '' : SourcedResult::of(self::NAME, $record)->text."\n\n";
        $block = is_string($record['title'] ?? null) ? $this->cards->card($paperId, $record['title']) : null;

        return (new ToolOutcome(
            $body.$text.$this->files->place($call, $run->turn->companyId, $paperId),
            actionInvocationId: $invocationId,
            handover: new ToolHandover(block: $block),
        ))->touching(...$touched);
    }

    /** Nezahozený dokument z `paper_id` ve firmě tahu, nebo `null`; dokument vymazaného zákazníka Bára nedostane (#297). */
    private static function paper(ToolCall $call): ?Paper
    {
        $id = RecordAddress::idOf(self::given($call, 'paper_id') ?? '', Papers::RECORD_KIND);

        return $id === null ? null : Papers::offered()->find($id);
    }

    /**
     * Bloky z volání, `null`, když je model neposlal. Blok, ze kterého přišlo jen `id`, je beze změny: obsah se opíše
     * z poslední verze dokumentu. Ostatní ověří akce.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function blocks(ToolCall $call, ?Paper $paper): ?array
    {
        $given = $call->input['blocks'] ?? null;
        if (! is_array($given)) {
            return null;
        }
        $kept = array_column($paper?->latestVersion()->content ?? [], null, 'id');
        $blocks = [];
        foreach ($given as $block) {
            /** @var array<string, mixed> $block */
            $block = is_array($block) ? array_filter($block, fn (mixed $value): bool => $value !== null) : [];
            $id = $block['id'] ?? null;
            $blocks[] = is_string($id) && count($block) === 1 ? $kept[$id] ?? $block : $block;
        }

        return $blocks;
    }

    /** @return list<string>|null kdo má podepsat, `null`, když to model neposlal; neznámou stranu odmítne akce */
    private static function signers(ToolCall $call): ?array
    {
        $signers = $call->input['signers'] ?? null;

        return is_array($signers) ? array_values(array_filter($signers, is_string(...))) : null;
    }

    /** Neprázdný text z argumentu modelu, jinak `null`. */
    private static function given(ToolCall $call, string $field): ?string
    {
        $value = $call->input[$field] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
