<?php

namespace App\Domain\Memories\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Memories\Events\MemoryRemembered;
use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemoryKind;
use App\Domain\Memories\MemoryOrigin;
use App\Domain\Memories\MemorySubject;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Bára si něco zapamatuje (CONTEXT: Paměť; návrh §4.1, §4.3, #284): fakt, preferenci nebo slovo
 * řemeslníka, k člověku, k zakázce, k řemeslníkovi (konkrétnímu členovi firmy), nebo bez vazby,
 * vždy s původem. Se
 * `$supersedes` je to oprava („ne, Novák odpovídá hned“): vznikne nová paměť a stará dostane
 * `forgotten_at`; její text zůstane jako historie, dokud ji řemeslník nenechá zapomenout
 * ({@see ForgetMemory}).
 *
 * Co je paměť a co dohoda, rozhoduje model dřív, než akci zavolá; akce text nečte a nic z něj
 * neodvozuje. Bez potvrzení se pamatují jen drobnosti (K5), proto ji zapíše, kdo jedná za
 * řemeslníka (`FreeForUser`). Zákazník Báře nic nenasadí, ani odkazem, ani textem zprávy
 * (`CustomerNever`): jeho slova jdou přes otázku řemeslníkovi.
 *
 * Text paměti je ve vstupu příkazu, proto akce nese {@see ForgettableInput}: zapomenutí ho
 * odtud vyprázdní podle `invocation_id`. Výsledek ani událost text nenesou.
 *
 * Že se paměť týká peněz (`$aboutMoney`), řekne model, když ji zapisuje; slyší ji pak jen vlastník
 * firmy ({@see MemoryAudience}, #975). Oprava paměti o penězích zůstane pamětí o penězích, i když
 * u opravy příznak chybí: nové znění téže věci nesmí zaznít před kolegou, před kterým nezaznělo
 * staré.
 *
 * Volá ji nástroj `remember` v režimu `tradesman` (#872) a s původem `from_customer` odložený
 * příkaz po odpovědi „Zapamatovat“ na poznámku od zákazníka (#873).
 */
final readonly class RememberMemory implements Action, CustomerNever, ForgettableInput, FreeForUser
{
    /** Paměť je jedna věc, kterou jde říct jednou větou; stejná mez jako u poznámky od zákazníka. */
    public const int MAX_TEXT_LENGTH = 500;

    /**
     * @param  string|null  $subjectId  ID člověka, zakázky, nebo uživatele (člena firmy), o kterém paměť je; u paměti bez vazby `null`
     * @param  string|null  $validUntil  okamžik ISO 8601, do kdy paměť platí („do pátku je na dovolené“)
     * @param  string|null  $supersedes  ID paměti, kterou tahle opravuje
     * @param  bool  $aboutMoney  paměť se týká peněz a slyší ji jen vlastník firmy
     */
    public function __construct(
        public string $subjectType,
        public ?string $subjectId,
        public string $kind,
        public string $text,
        public string $origin,
        public ?string $originRef = null,
        public ?string $validUntil = null,
        public ?string $supersedes = null,
        public bool $aboutMoney = false,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $now = CarbonImmutable::now();
        $subject = MemorySubject::tryFrom($this->subjectType) ?? throw new Rejection('invalid_subject', 'Paměť patří k člověku, k zakázce, k řemeslníkovi, nebo je bez vazby.');
        $kind = MemoryKind::tryFrom($this->kind) ?? throw new Rejection('invalid_kind', 'Neznámý druh paměti.');
        $origin = MemoryOrigin::tryFrom($this->origin) ?? throw new Rejection('invalid_origin', 'Neznámý původ paměti.');
        $text = trim($this->text);
        if ($text === '' || mb_strlen($text) > self::MAX_TEXT_LENGTH) {
            throw new Rejection('invalid_text', sprintf('Paměť je neprázdný text do %d znaků.', self::MAX_TEXT_LENGTH));
        }
        if ($this->originRef !== null && ! Str::isUuid($this->originRef)) {
            throw new Rejection('invalid_origin_ref', 'Odkaz na původ paměti není platné ID.');
        }
        $validUntil = $this->validUntil === null ? null : IsoTimeRange::instant($this->validUntil);
        if ($this->validUntil !== null && ($validUntil === null || $validUntil <= $now)) {
            throw new Rejection('invalid_valid_until', 'Platnost paměti musí být okamžik v budoucnu.');
        }
        $subjectColumns = $this->subjectColumns($subject);
        $superseded = $this->supersedes === null ? null : LockedAggregate::find(Memory::class, $this->supersedes);
        if ($superseded !== null && $superseded->forgotten_at !== null) {
            throw new Rejection('memory_not_current', 'Tuhle paměť už Bára nedrží, opravit ji nejde.');
        }

        $memory = Memory::query()->create([
            'subject_type' => $subject,
            ...$subjectColumns,
            'kind' => $kind,
            'text' => $text,
            'origin' => $origin,
            'origin_ref' => $this->originRef === null ? null : strtolower($this->originRef),
            'valid_until' => $validUntil,
            'supersedes_id' => $superseded?->id,
            'invocation_id' => $context->invocationId,
            'about_money' => $this->aboutMoney || $superseded?->about_money === true,
        ]);
        $superseded?->update(['forgotten_at' => $now]);

        $context->record(MemoryRemembered::class, $memory->id, [
            'kind' => $kind->value,
            'about' => $subject->value,
            'origin' => $origin->value,
            'supersedes_id' => $superseded?->id,
        ]);

        return ['memory_id' => $memory->id, 'supersedes_id' => $superseded?->id];
    }

    /**
     * Paměť, kterou akce s tímto výsledkem zapsala, i když ji Bára mezitím přestala držet: zbyla
     * kostra, která dál říká, k čemu paměť patřila. Slouží potvrzení zápisu tomu, kdo zapsal;
     * co Bára drží a smí si vybavit, čte jen {@see HeldMemories}.
     */
    public static function written(Result $result): Memory
    {
        return Memory::query()->whereKey($result->data['memory_id'] ?? null)->firstOrFail();
    }

    /**
     * Sloupec subjektu s jeho ID. Člověk, zakázka i člen se hledají ve firmě akce: cizí nebo
     * neexistující ID je 404, ne paměť bez vazby.
     *
     * @return array<string, string>
     *
     * @throws Rejection
     */
    private function subjectColumns(MemorySubject $subject): array
    {
        $column = $subject->column();

        if ($column === null) {
            return $this->subjectId === null ? [] : throw new Rejection('invalid_subject', 'Paměť bez vazby žádné ID nemá.');
        }
        if ($this->subjectId === null) {
            throw new Rejection('invalid_subject', 'Chybí, ke komu nebo k čemu paměť patří.');
        }
        $subject->mustExist($this->subjectId);

        return [$column => strtolower($this->subjectId)];
    }
}
