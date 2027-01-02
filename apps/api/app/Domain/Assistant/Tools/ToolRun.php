<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Actions\Actor;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubjects;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\CitedAgreements;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalPayload;
use App\Domain\Proposals\Types\Approval\ApprovalType;

/**
 * Za jaký tah a s jakým klíčem idempotence se volání nástroje provádí. Klíč je odvozený
 * `turn:{turn_id}:{krok}:{index}` (ADR 0041): stabilní po uložení odpovědi modelu, nezávislý
 * na poskytovateli.
 */
final readonly class ToolRun
{
    /** Vstup nástroje s odkazem na dohodu, podle které krok vznikl (#1219); nástroj ho do schématu přidá {@see self::withAgreement()}. */
    public const string AGREEMENT = 'agreement_id';

    /** TODO(#746): text pro model bez evalu. */
    public const string AGREEMENT_DESCRIPTION = 'ID dohody ze složky (řádek „- id …“), podle které tohle děláš; jinak ho vynech.';

    public function __construct(
        public AssistantTurn $turn,
        public string $idempotencyKey,
        private Actor $actor,
        /**
         * Jména nástrojů, které model zavolal v téže odpovědi za tímhle voláním a teprve proběhnou.
         *
         * @var list<string>
         */
        public array $laterTools = [],
    ) {}

    /**
     * Zápisový nástroj jde přes `Actions::run` za parťáka tak, jak v tahu jedná režim, pod stropem
     * verdiktu z rozhodnutí brány (#344): akci přísnější, než brána pustila, nebo jiného zákazníka
     * `Actions::run` odmítne.
     */
    public function actor(): Actor
    {
        return $this->actor;
    }

    /**
     * Návrh z volání `$call` v tomto běhu: nese tah, volání a verzi agenta (návrh §1.4) a klíč
     * běhu, nebo `$key` odvozený z něj, takže obnovený tah druhý návrh nezaloží. Jediné místo,
     * kde se návrh z volání nástroje skládá (otázka, schválení, zpráva o provedení). `$groupKey` je klíč
     * pojistky proti opakování (#226), pod kterým smí čekat jen jeden návrh. Odkaz na dohodu ({@see self::AGREEMENT}) bere
     * z volání ({@see self::agreement()}) i se složkou, ve které ho Bára viděla ({@see self::folder()}).
     *
     * @param  array<string, mixed>  $payload
     */
    public function proposal(ToolCall $call, string $type, SubjectRef $subject, array $payload, About $about, ?string $key = null, ?string $groupKey = null, bool $agreementFirst = false): RaiseProposal
    {
        $agreement = self::agreement($call);
        $folder = $agreement === null ? null : $this->folder();

        return new RaiseProposal(
            type: $type,
            subjectType: $subject->type,
            subjectId: $subject->id,
            payload: $payload,
            idempotencyKey: $key ?? $this->idempotencyKey,
            turnId: $this->turn->id,
            toolCallId: $call->id,
            agentVersion: $this->turn->agentVersion,
            groupKey: $groupKey,
            ruleVersionId: $agreement,
            ruleSubjectType: $folder?->type,
            ruleSubjectId: $folder?->id,
            agreementFirst: $agreementFirst,
            about: $about,
        );
    }

    /**
     * Složka, ve které Bára dohody k odkazu dostala (review #2090 S1): složka subjektu tahu (myšlení nad zakázkou, místností,
     * firmou), ne subjektu karty; karta šablony stojí nad místností i v tahu nad zakázkou a dohoda rozsahu zakázky by se jinak
     * neuznala. Rozhovor řemeslníka vlastní složku nemá: `null` a {@see RaiseProposal} ověří proti složce karty. Subjekt tahu
     * je při přehrání týž, vstup akce se nezmění.
     */
    private function folder(): ?SubjectRef
    {
        return app(DossierSubjects::class)->find($this->turn->subjectType) === null ? null : new SubjectRef($this->turn->subjectType, $this->turn->subjectId);
    }

    /**
     * Karta schválení z volání `$call`: co řemeslník uvidí a jaký příkaz se po souhlasu provede; s `$groupKey` pod klíčem
     * skupiny, pod kterým smí čekat jen jedna karta.
     */
    public function approval(ToolCall $call, Deferral $deferral, ?string $groupKey = null): RaiseProposal
    {
        return $this->proposal($call, ApprovalType::NAME, $deferral->subject, ApprovalPayload::of($deferral->summary, $deferral->command), About::card(), groupKey: $groupKey, agreementFirst: $deferral->agreementFirst);
    }

    /**
     * Odkaz na dohodu z volání `$call`, jak ho model poslal; ověří ho založení návrhu ({@see CitedAgreements}), takže
     * přehrání tahu dá týž vstup. Čte se u každého volání: nástroj bez vstupu {@see self::AGREEMENT} ho má zakázaný
     * schématem (`additionalProperties: false`), a kdyby ho schéma propustilo, uzná se zase jen dohoda, kterou Bára
     * k subjektu karty dostává ve složce (review #2090 L4).
     */
    private static function agreement(ToolCall $call): ?string
    {
        $cited = $call->input[self::AGREEMENT] ?? null;

        return is_string($cited) ? $cited : null;
    }

    /**
     * Schéma nástroje `$schema` s volitelným odkazem na dohodu (#1219), pro nástroj, jehož karta z myšlení může vzniknout
     * podle dohody. Do `required` nejde: volání bez odkazu je dál platné. Strict nástroj volitelnou vlastnost mít nesmí
     * ({@see SchemaBudget}), proto jen u nestrict nástrojů.
     *
     * @param  array<string, mixed>  $schema  objekt s `properties`
     * @return array<string, mixed>
     */
    public static function withAgreement(array $schema): array
    {
        /** @var array<string, mixed> $properties */
        $properties = $schema['properties'] ?? [];
        $properties[self::AGREEMENT] = ['type' => ['string', 'null'], 'description' => self::AGREEMENT_DESCRIPTION];

        return [...$schema, 'properties' => $properties];
    }
}
