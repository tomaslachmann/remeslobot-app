<?php

namespace App\Domain\Assistant\Tools\Remember;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\Memories\HeldMemoryAddress;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubjects;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\CompanyRoles;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Memories\Actions\ForgetMemory;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemoryKind;
use App\Domain\Memories\MemoryOrigin;
use App\Support\Tenancy\CompanyContext;

/**
 * Zápisový nástroj `remember(subject, kind, text, affects_customer_or_money, about_money)` (#872, návrh §4.1):
 * Bára si zapamatuje drobnost, kterou jí řemeslník řekl, s původem `said` a k tomu, ke komu nebo
 * k čemu patří ({@see RememberSubjects}). Jen v rozhovoru s řemeslníkem: zákazník Báře nic
 * nenasadí, jeho slova jdou přes `relay_customer_note`.
 *
 * Co je drobnost a co mění, jak Bára jedná se zákazníkem nebo jaké dává ceny a slevy, posoudí
 * Bára a řekne to polem `affects_customer_or_money`; kód směruje jen podle něj a podle `about_money`
 * a text nečte (ADR 0041). Bez potvrzení se pamatují jen drobnosti (K5). Co mění jednání se
 * zákazníkem, se jako paměť neuloží: je to dohoda a Bára ji navrhne nástrojem `propose_rule`
 * (zakladatel 18. 11. 2026: „Dohoda, poznámka = paměť (Recommended)“, #261). Ceny a slevy se
 * neuloží vůbec, ani jako dohoda (zakladatel 5. 11. 2026: „Sleva se nepovoluje nikdy, ani větou“):
 * Bára dostane {@see ProposeRuleTool::NO_PRICE_RULES}. Fakt s částkou drobnost je.
 *
 * Že je drobnost o penězích („Novák dluží 12 400 Kč“), řekne Bára polem `about_money` (#975); kód
 * text nečte. Takovou paměť pak slyší jen vlastník firmy ({@see MemoryAudience}). Paměť vznikne
 * jako běžná jen s výslovným `false`; cokoli jiného je paměť o penězích. Když ji Bára zapíše
 * v rozhovoru s členem, který vlastníkem není, výsledek jí řekne, že ji před ním příště nevybaví.
 *
 * Oprava („ne, klíče jsou u sousedky“) je totéž volání s polem `replaces` (#905): adresa paměti,
 * kterou nová věta nahrazuje. Bára pak drží jen novou; opravit jde jen to, co před řemeslníkem
 * drží ({@see HeldMemoryAddress}).
 *
 * Obnovené volání vezme původní výsledek dřív, než cokoli hledá nebo zapisuje: když řemeslník
 * paměť mezitím nechal zapomenout ({@see ForgetMemory}), vstup příkazu je vyprázdněný a nový zápis
 * pod stejným klíčem by skončil jako cizí klíč (recenze #876).
 */
final readonly class RememberTool implements TurnTool
{
    public const string NAME = 'remember';

    /** Co mění jednání se zákazníkem, je dohoda (#261): Bára ji navrhne přes `propose_rule`. TODO(#746): text pro model bez evalu. */
    public const string AGREEMENT = 'Nic se neuložilo jako paměť: mění to, jak jednáš se zákazníkem, a to je dohoda. '
        .'Navrhni ji řemeslníkovi nástrojem propose_rule, potvrdí ji a pak se tím budeš řídit.';

    public const string REMEMBERED = 'Zapamatováno. Řemeslníkovi řekni, k čemu to patří, ať případnou záměnu hned pozná.';

    /** Pro Báru, když paměť o penězích zapsala členovi, který vlastníkem firmy není. */
    public const string OWNER_ONLY = 'Je to o penězích, takže to víš jen pro vlastníka firmy. Ten, s kým mluvíš, vlastníkem není: '
        .'příště mu to neřekneš a opravit ani zapomenout to s ním nepůjde. Řekni mu to.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Zapamatuješ si drobnost, kterou ti řemeslník řekl: fakt, jeho zvyk, nebo jeho slovo. '
        .'Řekni, ke komu nebo k čemu patří. Co mění, jak jednáš se zákazníkem, drobnost není, je to dohoda pro propose_rule. '
        .'Ceny a slevy jako trvalé pravidlo nenastavíš vůbec.';

    public const string NOTHING_REPLACED = HeldMemoryAddress::NOT_HELD.' Nic se neuložilo.';

    public function __construct(
        private RememberSubjects $subjects,
        private HeldMemoryAddress $held,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'subject' => ['type' => 'string', 'enum' => $this->subjects->names(), 'description' => 'O kom nebo o čem to je: person o člověku (zvonit dvakrát, mají psa), job o zakázce (klíče jsou pod rohožkou), tradesman o řemeslníkovi, se kterým mluvíš, jako o člověku: zvyky, klid, slovník, co ti svěřil (mezi 12 a 13 má klid, kolínko = přechodová lišta); vidí to jen on. none je, jak se ve firmě pracuje; uvidí to i kolegové.'],
                'name' => ['type' => 'string', 'maxLength' => 120, 'description' => 'U person a job: celé jméno člověka nebo zákazníka zakázky v 1. pádě, nebo tolik z něj, kolik řemeslník řekl.'],
                'person_id' => ['type' => 'string', 'description' => 'ID člověka z předchozího výsledku s kandidáty.'],
                'job_id' => ['type' => 'string', 'description' => 'ID zakázky z předchozího výsledku, když jich má zákazník víc.'],
                'kind' => ['type' => 'string', 'enum' => array_column(MemoryKind::cases(), 'value'), 'description' => 'fact je fakt, preference je zvyk nebo přání, vocabulary je slovo, kterému řemeslník říká po svém (kolínko = přechodová lišta).'],
                'text' => ['type' => 'string', 'maxLength' => RememberMemory::MAX_TEXT_LENGTH, 'description' => 'Co si zapamatovat, jednou větou, aby dávala smysl i bez rozhovoru.'],
                'replaces' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Jen když tím opravuješ věc, kterou si už pamatuješ: její adresa (memories/id). Starou pak nahradí tahle.'],
                'affects_customer_or_money' => ['type' => 'boolean', 'description' => 'true, když to mění, jak jednáš se zákazníkem, nebo jaké dáváš ceny a slevy (co komu slíbit nebo napsat). Fakt o člověku nebo zakázce je false, i když je v něm částka.'],
                'about_money' => ['type' => 'boolean', 'description' => 'true, když jde o peníze: kdo kolik dluží nebo zaplatil, kolik co stálo, jakou komu dát cenu nebo slevu. Takovou věc řekneš jen vlastníkovi firmy, kolegům ani zákazníkům ne. Když váháš, pošli true.'],
            ],
            'required' => ['subject', 'kind', 'text', 'affects_customer_or_money', 'about_money'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return RememberMemory::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        // TODO(#69): Hlídač smí `remember` jen s `affects_customer_or_money = false` (#1157); to pole přinese #69.
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Paměť vznikne jen s výslovným `false`; cokoli jiného je dohoda pro `propose_rule`, a když jde
        // o peníze (cokoli jiného než `false`), ceny a slevy, které trvalým pravidlem nejsou nikdy.
        if (($call->input['affects_customer_or_money'] ?? null) !== false) {
            return new ToolOutcome(($call->input['about_money'] ?? null) === false ? self::AGREEMENT : ProposeRuleTool::NO_PRICE_RULES);
        }
        $actions = app(Actions::class);
        $earlier = $actions->completed($run->actor(), RememberMemory::class, $run->idempotencyKey);
        if ($earlier !== null) {
            return $this->outcome($earlier, $run);
        }
        // Prázdné `replaces` je jako žádné: nic se neopravuje.
        $replaces = trim(self::text($call->input['replaces'] ?? null));
        $supersedes = $replaces === '' ? null : CompanyContext::run($run->turn->companyId, fn (): ?string => $this->held->id($replaces, $run->actor()));
        if ($replaces !== '' && $supersedes === null) {
            return ToolOutcome::error(self::NOTHING_REPLACED);
        }
        // Schéma volání ověřila brána, subjekt je jeden z registrovaných.
        $subject = $this->subjects->get(self::text($call->input['subject'] ?? null));
        $subjectId = CompanyContext::run($run->turn->companyId, fn (): string|ToolOutcome|null => $subject->resolve($call, $run));
        if ($subjectId instanceof ToolOutcome) {
            return $subjectId;
        }

        return $this->outcome($actions->run(
            $run->actor(),
            new RememberMemory(
                $subject->name(), $subjectId, self::text($call->input['kind'] ?? null), self::text($call->input['text'] ?? null), MemoryOrigin::Said->value,
                supersedes: $supersedes,
                // Běžná paměť jen s výslovným `false`; cokoli jiného slyší jen vlastník.
                aboutMoney: ($call->input['about_money'] ?? null) !== false,
            ),
            $run->idempotencyKey,
        ), $run);
    }

    /**
     * Výsledek říká, k čemu se paměť uložila, a dává adresu právě zapsané paměti, aby ji Bára mohla
     * hned zapomenout nebo opravit. Subjekt se bere podle jejího řádku: po obnově i po zapomenutí je
     * stejný, protože kostra paměti subjekt drží dál. Řádek paměti se nikdy nemaže. Paměť
     * o penězích zapsaná členovi, který vlastníkem není, k tomu dostane {@see self::OWNER_ONLY}.
     */
    private function outcome(Result $result, ToolRun $run): ToolOutcome
    {
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, "Nic se neuložilo: {$result->reason}");
        }
        [$saved, $ownerOnly] = CompanyContext::run($run->turn->companyId, function () use ($result, $run): array {
            $memory = RememberMemory::written($result);

            return [[
                'saved_to' => $this->subjects->get($memory->subject_type->value)->savedTo($memory),
                'address' => (new RecordAddress(MemoriesRecordKind::NAME, $memory->id))->toString(),
            ], $memory->about_money && ! CompanyRoles::ownerActs($run->actor())];
        });

        return ToolOutcome::fromAction($result, implode("\n\n", [SourcedResult::of(self::NAME, $saved)->text, self::REMEMBERED, ...($ownerOnly ? [self::OWNER_ONLY] : [])]));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
