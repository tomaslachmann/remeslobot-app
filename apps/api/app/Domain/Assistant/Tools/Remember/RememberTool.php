<?php

namespace App\Domain\Assistant\Tools\Remember;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Watcher\WatcherMode;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\Memories\HeldMemoryAddress;
use App\Domain\Assistant\Tools\OwnWording;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubjects;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\BankAccounts\AccountNumberMentions;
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
 * Zápisový nástroj `remember(subject, kind, text, affects_customer_or_money, about_money, origin)` (#872, návrh §4.1):
 * Bára si zapamatuje drobnost a k tomu, ke komu nebo k čemu patří ({@see RememberSubjects}). V rozhovoru
 * s řemeslníkem s původem `said` (řekl jí to), nebo `observed` (všimla si sama), podle pole `origin`; bez něj `said`.
 * V myšlení (Hlídač, #1221) jen `observed`: s nikým nemluví, takže jí to nikdo neřekl (ADR 0044: drobnost si parťák
 * zapíše sám „s původem ‚všimla jsem si‘“), a paměť `said` by zazněla i před zákazníkem, jehož obsah Hlídač čte.
 * Režim zákazník nástroj nemá: zákazník Báře nic nenasadí, jeho slova jdou přes `relay_customer_note`.
 *
 * Co je drobnost a co mění, jak Bára jedná se zákazníkem nebo jaké dává ceny a slevy, posoudí
 * Bára a řekne to polem `affects_customer_or_money`; kód směruje jen podle něj a text nečte
 * (ADR 0041). Bez potvrzení se pamatují jen drobnosti (K5). Co mění jednání se zákazníkem, ceny
 * nebo slevy, se jako paměť neuloží: je to dohoda a Bára ji navrhne nástrojem `propose_rule`
 * (zakladatel 18. 11. 2026: „Dohoda, poznámka = paměť (Recommended)“, #261). Ceny a slevy
 * trvalým pravidlem nejsou nikdy; odfiltruje je jen `propose_rule` ({@see ProposeRuleTool::NO_PRICE_RULES}),
 * hranice je na jednom místě (orchestrátor 21. 11. 2026, review #1265 kolo 2). Fakt s částkou
 * drobnost je.
 *
 * Že je drobnost o penězích („Novák dluží 12 400 Kč“), řekne Bára polem `about_money` (#975); kód
 * text nečte. Takovou paměť pak slyší jen vlastník firmy ({@see MemoryAudience}). Paměť vznikne
 * jako běžná jen s výslovným `false`; cokoli jiného je paměť o penězích. Když ji Bára zapíše
 * v rozhovoru s členem, který vlastníkem není, výsledek jí řekne, že ji před ním příště nevybaví.
 *
 * Paměť o penězích s původem `said` se uloží jako řečená, jen když tu částku řemeslník v rozhovoru opravdu řekl
 * ({@see SaidAmount}, #2378); jinak jako vlastní postřeh. Neodmítá se.
 *
 * Oprava („ne, klíče jsou u sousedky“) je totéž volání s polem `replaces` (#905): adresa paměti,
 * kterou nová věta nahrazuje. Bára pak drží jen novou; opravit jde jen to, co před řemeslníkem
 * drží ({@see HeldMemoryAddress}).
 *
 * Číslo bankovního účtu do paměti nepatří (#1557): účty jsou údaje firmy a paměť by je zdvojila a zastarala. Text
 * s číslem účtu nebo IBAN ({@see AccountNumberMentions}) se neuloží ani jako dohoda a Bára dostane, kde účty jsou.
 *
 * Obnovené volání vezme původní výsledek dřív, než cokoli hledá nebo zapisuje: když řemeslník
 * paměť mezitím nechal zapomenout ({@see ForgetMemory}), vstup příkazu je vyprázdněný a nový zápis
 * pod stejným klíčem by skončil jako cizí klíč (recenze #876).
 *
 * Znění paměti napsala Bára sama ({@see OwnWording}, #1717): volání částku v odpovědi nedokládá, v tahu zápisu ani později.
 */
final readonly class RememberTool implements OwnWording
{
    public const string NAME = 'remember';

    /** Co mění jednání se zákazníkem, je dohoda (#261): Bára ji navrhne přes `propose_rule`. TODO(#746): text pro model bez evalu. */
    public const string AGREEMENT = 'Nic se neuložilo jako paměť: mění to, jak jednáš se zákazníkem, a to je dohoda. '
        .'Navrhni ji řemeslníkovi nástrojem propose_rule, potvrdí ji a pak se tím budeš řídit.';

    /**
     * Totéž v myšlení: Hlídač dohodu nabídne s důkazem (`propose_rule` s `evidence`, #1214).
     * TODO(#746): text pro model bez evalu.
     */
    public const string AGREEMENT_IN_THINKING = 'Nic se neuložilo jako paměť: mění to, jak jednáš se zákazníkem, a to je dohoda, kterou potvrzuje řemeslník. '
        .'Sama ji tady nezapíšeš. Nabídni mu ji nástrojem propose_rule s důkazem (evidence), vybere na kartě, pro koho platí.';

    /** V myšlení s nikým nemluví: co si pamatuje, si všimla sama. TODO(#746): text pro model bez evalu. */
    public const string OBSERVED_ONLY = 'Nic se neuložilo: teď s nikým nemluvíš, nikdo ti to neřekl. Když si to chceš zapamatovat, pošli origin observed.';

    /**
     * V myšlení se neopravuje: oprava starou paměť zapomene a zapomenout bez řemeslníka nejde (`ForgetMemory`, review #1290 B1;
     * akce to odmítne i sama, `RememberMemory::CUSTOMER_SIDE`). TODO(#746): text pro model bez evalu.
     */
    public const string REPLACE_IN_THINKING = 'Nic se neuložilo: teď s nikým nemluvíš a opravit paměť jde jen s řemeslníkem. '
        .'Když se něco změnilo, řekni mu to.';

    public const string REMEMBERED = 'Zapamatováno. Řemeslníkovi řekni, k čemu to patří, ať případnou záměnu hned pozná.';

    /** Pro Báru, když částku zapsala jako řečenou, ale v jeho slovech není (#2378). TODO(#746): text pro model bez evalu. */
    public const string NOT_SAID = 'Uložilo se to jako tvůj vlastní postřeh: v tom, co ti řemeslník v tomhle rozhovoru řekl, ta částka není. '
        .'Říkej ji jen jako domněnku. Když ti ji potvrdí, zapiš ji znovu s adresou téhle paměti v replaces.';

    /** Pro Báru, když paměť o penězích zapsala členovi, který vlastníkem firmy není. */
    public const string OWNER_ONLY = 'Je to o penězích, takže to víš jen pro vlastníka firmy. Ten, s kým mluvíš, vlastníkem není: '
        .'příště mu to neřekneš a opravit ani zapomenout to s ním nepůjde. Řekni mu to.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Zapamatuješ si drobnost, kterou ti řemeslník řekl nebo které sis všimla sama: fakt, zvyk, nebo jeho slovo. '
        .'Řekni, ke komu nebo k čemu patří. Co mění, jak jednáš se zákazníkem, drobnost není, je to dohoda pro propose_rule.';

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
                'about_money' => ['type' => 'boolean', 'description' => 'true, když jde o peníze: kdo kolik dluží nebo zaplatil, kolik co stálo. Takovou věc řekneš jen vlastníkovi firmy, kolegům ani zákazníkům ne. Když váháš, pošli true.'],
                'origin' => ['type' => 'string', 'enum' => [MemoryOrigin::Said->value, MemoryOrigin::Observed->value], 'description' => 'said, když ti to řekl nebo napsal řemeslník, se kterým mluvíš; observed, když sis toho všimla sama a nikdo ti to neřekl (pak to řekneš jako domněnku). Když s nikým nemluvíš, jen observed. Bez pole said.'],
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
        // Hlídač jen drobnosti s původem `observed` (#1221); zákazník nikdy (ADR 0044: „Režim zákazník se neučí nikdy“).
        return [AssistantMode::Tradesman, AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Paměť vznikne jen s výslovným `false`; cokoli jiného je dohoda pro `propose_rule` (ceny a slevy odmítne tam).
        // S řemeslníkem Bára mluví, jen když jedná za uživatele; Hlídač jinak za nikoho ({@see WatcherMode::actor()}).
        // Za člena jedná jen volání nástroje se značkou `FollowsTradesmanAnswer` po jeho odpovědi na kartu (#1927). Aktér se
        // počítá pro každé volání zvlášť a tenhle nástroj značku nemá, takže v myšlení tu dál jedná za nikoho a hranice #1221
        // drží (test 6 ve `WatcherActsForAnswererTest`).
        $conversation = $run->actor()->actsForUser();
        // Číslo účtu nepatří ani do dohody, proto dřív než větev pro `propose_rule` (review #1654 S2).
        if (AccountNumberMentions::in(self::text($call->input['text'] ?? null))) {
            return ToolOutcome::error(AccountNumberMentions::REFUSAL);
        }
        if (($call->input['affects_customer_or_money'] ?? null) !== false) {
            return new ToolOutcome($conversation ? self::AGREEMENT : self::AGREEMENT_IN_THINKING);
        }
        // Jen tyhle dva původy: seznámení a poznámka od zákazníka mají vlastní cestu. Schéma ověřila brána.
        $asked = ($call->input['origin'] ?? null) === MemoryOrigin::Observed->value ? MemoryOrigin::Observed : MemoryOrigin::Said;
        if ($asked === MemoryOrigin::Said && ! $conversation) {
            return ToolOutcome::error(self::OBSERVED_ONLY);
        }
        $actions = app(Actions::class);
        $earlier = $actions->completed($run->actor(), RememberMemory::class, $run->idempotencyKey);
        if ($earlier !== null) {
            return $this->outcome($earlier, $run, $asked);
        }
        // Prázdné `replaces` je jako žádné: nic se neopravuje.
        $replaces = trim(self::text($call->input['replaces'] ?? null));
        if ($replaces !== '' && ! $conversation) {
            return ToolOutcome::error(self::REPLACE_IN_THINKING);
        }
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

        $text = self::text($call->input['text'] ?? null);
        // Běžná paměť jen s výslovným `false`; cokoli jiného slyší jen vlastník.
        $aboutMoney = ($call->input['about_money'] ?? null) !== false;
        // Z kontejneru až při použití: slova řemeslníka stojí na subjektu rozhovoru (cyklus závislostí).
        $origin = $asked === MemoryOrigin::Said && $aboutMoney && ! app(SaidAmount::class)->supported($run, $text) ? MemoryOrigin::Observed : $asked;

        return $this->outcome($actions->run(
            $run->actor(),
            new RememberMemory(
                $subject->name(), $subjectId, self::text($call->input['kind'] ?? null), $text, $origin->value,
                supersedes: $supersedes,
                aboutMoney: $aboutMoney,
            ),
            $run->idempotencyKey,
        ), $run, $asked);
    }

    /**
     * Výsledek říká, k čemu se paměť uložila, a dává adresu právě zapsané paměti, aby ji Bára mohla
     * hned zapomenout nebo opravit. Subjekt se bere podle jejího řádku: po obnově i po zapomenutí je
     * stejný, protože kostra paměti subjekt drží dál. Řádek paměti se nikdy nemaže. Paměť
     * o penězích zapsaná členovi, který vlastníkem není, k tomu dostane {@see self::OWNER_ONLY}; v myšlení s nikým
     * nemluví, takže ne. Že se paměť místo `said` uložila jako vlastní postřeh, řekne {@see self::NOT_SAID}, podle řádku, takže i po obnově.
     *
     * @param  MemoryOrigin  $asked  původ, se kterým ji Bára zapisovala
     */
    private function outcome(Result $result, ToolRun $run, MemoryOrigin $asked): ToolOutcome
    {
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, "Nic se neuložilo: {$result->reason}");
        }
        [$saved, $ownerOnly, $notSaid] = CompanyContext::run($run->turn->companyId, function () use ($result, $run, $asked): array {
            $memory = RememberMemory::written($result);

            return [[
                'saved_to' => $this->subjects->get($memory->subject_type->value)->savedTo($memory),
                'address' => (new RecordAddress(MemoriesRecordKind::NAME, $memory->id))->toString(),
            ], $memory->about_money && $run->actor()->actsForUser() && ! CompanyRoles::ownerActs($run->actor()), $memory->origin !== $asked];
        });

        return ToolOutcome::fromAction($result, implode("\n\n", [SourcedResult::of(self::NAME, $saved)->text, self::REMEMBERED, ...($notSaid ? [self::NOT_SAID] : []), ...($ownerOnly ? [self::OWNER_ONLY] : [])]));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
