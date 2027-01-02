<?php

namespace Tests\Support;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Actions\Targets\Certainty;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\AgreeSignedRule;
use App\Domain\Rules\Activities\OptionalActivities;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Consent;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Initiator;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Authorization\Topic;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\RuleTargets;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Signatures\DeviceKey;

/**
 * Harness pro testy dohod: potvrzení dohody řemeslníkem přes `Actions::run` a čtení v kontextu firmy.
 */
final class Rules
{
    /** Věta pro druh, který ji skládá z parametrů sám (`ComposesSentence`, #260 b3): volajícího se nečte. */
    public const string COMPOSED = '(věta se skládá z parametrů)';

    /** Člověk z přípravy testu, jehož ID slepý fake smí poslat (důvod v `knows`). */
    public static function knownPerson(string $id): string
    {
        BlindFake::knows($id, 'člověk z přípravy testu; Bára ho v rozhovoru najde přes search_records (test „s adresou z výsledku search_records“), tady ten krok test vynechává');

        return $id;
    }

    /** Test chyby: ID rozsahu nebo dohody, které nástroj má odmítnout; test ho posílá schválně. */
    public static function refused(string $id): string
    {
        BlindFake::knows($id, 'test chyby: id z přípravy testu nebo jiné firmy, které nástroj má odmítnout; posílá ho schválně');

        return $id;
    }

    /**
     * Dohodu, která chce podpis (povolení peněz), podepíše vlastní řemeslník s klíčem ({@see self::agreeSigned()}).
     *
     * @param  array<mixed>  $params
     * @param  list<string>  $settles  verze, u jejichž střetu s ní řemeslník řekl „Jednej sama“
     */
    public static function agree(
        Company $company,
        string $kind,
        string $scopeType,
        ?string $scopeId,
        string $sentence,
        array $params = [],
        ?string $supersedes = null,
        ?Actor $actor = null,
        string $origin = 'sentence',
        array $settles = [],
        ?array $ends = null,
    ): Result {
        $rule = new AgreeRule($kind, $scopeType, $scopeId, $sentence, $origin, $params, supersedes: $supersedes, settles: $settles, ends: $ends);

        if (self::signs($rule)) {
            return $actor === null
                ? self::agreeSigned($company, $rule)
                : throw new LogicException('Dohodu, která chce podpis, podepisuje v testech řemeslník z agreeSigned(); jiného aktéra pošli přímo přes Actions.');
        }

        return CompanyActions::run($company, $rule, actor: $actor ?? self::tradesman($company));
    }

    /**
     * Dohoda o komunikaci jen o zprávách, které Bára zákazníkům zahajuje sama (`initiated_only`), v oblasti `$area`
     * (`null` = o všech) na rozsahu: `log` je ticho, které dřív nesla úroveň samostatnosti, `alert` výslovné „dávej
     * vědět“, které při převodu dostaly ostatní dohody firmy (ADR 0051, Převod `alone`). Vrátí ID verze.
     */
    public static function agreeInitiatedNotify(Company $company, string $mode, ?string $area, string $scopeType = 'company', ?string $scopeId = null): string
    {
        return self::id(self::agree($company, 'notify', $scopeType, $scopeId, self::COMPOSED, ['mode' => $mode, 'initiated_only' => true, ...($area === null ? [] : ['about' => $area])]));
    }

    /** Dohoda o činnosti `$activity` (bez ní měsíční balík pro účetní): zapnutá, nebo vypnutá; platnou nahradí. Vrátí ID verze. */
    public static function activity(Company $company, bool $enabled, string $activity = 'accountant_pack'): string
    {
        $current = CompanyContext::run($company->id, fn () => array_find(app(RulesInEffect::class)->layered('activity', app(RuleTargets::class)->company()), fn (RuleInEffect $rule): bool => ($rule->params['topic'] ?? null) === $activity));

        return self::id(self::agree($company, 'activity', 'company', null, self::COMPOSED, ['activity' => $activity, 'enabled' => $enabled], $current?->versionId));
    }

    /** Všechny volitelné činnosti z registru zapnuté, jen `$off` vypnuté: test tak nezávisí na tom, kolik jich aplikace má. */
    public static function activities(Company $company, string ...$off): void
    {
        foreach (app(OptionalActivities::class)->all() as $activity) {
            self::activity($company, ! in_array($activity->name(), $off, true), $activity->name());
        }
    }

    /** Zapnuté všechny činnosti kromě `$activity`, o které zůstane firma bez dohody. */
    public static function otherActivities(Company $company, string $activity): void
    {
        foreach (array_diff(app(OptionalActivities::class)->names(), [$activity]) as $other) {
            self::activity($company, true, $other);
        }
    }

    /** Dohoda, kterou řemeslník podepsal skutečným klíčem svého zařízení, jako po schválené kartě (#1617). */
    public static function agreeSigned(Company $company, AgreeRule $rule): Result
    {
        // Bez členství: druhý pracovník firmy by změnil, komu se nabízí termíny.
        $user = Companies::user()->id;
        $approved = new ApprovedCommand($company->id, $user, (string) Str::uuid7(), hash('sha256', 'karta'), new SubjectRef('room', (string) Str::uuid7()), [], ['decision' => 'approve'], 'klic');
        // Test s falešným ověřením (`AcceptSignatures`) skutečný podpis nepřijme.
        $signature = app(SignatureVerifier::class) instanceof AcceptSignatures ? Quotes::SIGNED : DeviceKey::registeredFor($user)->sign($approved->signedMessage());

        return app(Actions::class)->run(Actor::tradesman($company->id, $user), AgreeSignedRule::fromApproved($approved, $rule), signature: $signature);
    }

    /** Chce dohoda podpis? Neplatný vstup ho nechce, odmítne ho až akce. */
    private static function signs(AgreeRule $rule): bool
    {
        try {
            return $rule->needsSignature();
        } catch (Rejection) {
            return false;
        }
    }

    /**
     * Výchozí dohoda nové firmy o zprávách, které Bára zákazníkovi zahajuje sama (#2023), přesně jak ji dodá
     * {@see DefaultAgreements}; ostatní výchozí dohody se nezapíšou. Vrátí ID verze.
     */
    public static function messagesDefault(Company $company): string
    {
        $default = array_values(array_filter(app(DefaultAgreements::class)->forNewCompany(), fn (AgreeRule $rule) => ($rule->params['area'] ?? null) === 'messages'));

        return self::id(CompanyActions::run($company, $default[0], actor: self::tradesman($company)));
    }

    /** ID verze z výsledku akce; odmítnutí shodí test se jménem důvodu. */
    public static function id(Result $result): string
    {
        return CompanyActions::string($result->data['rule_version_id'] ?? null, 'Akce dohodu nepotvrdila: '.json_encode($result->data));
    }

    /** Dohoda (identita) zapsaná mimo akci dohod, pro surové verze. */
    public static function identity(Company $company, RuleState $state = RuleState::Active): string
    {
        $id = (string) Str::uuid7();
        self::run($company, new InsertRow('rules', ['id' => $id, 'company_id' => $company->id, 'state' => $state->value, 'version' => 1]));

        return $id;
    }

    /**
     * Platná dohoda zapsaná rovnou do databáze: mimo cestu řemeslníka, třeba na rozsahu, který přidal test.
     * Rozhodování čte dohody z databáze a o nabídce druhu neví.
     *
     * @param  array<string, mixed>  $params
     * @param  list<string>  $settles  ID verzí, u kterých řemeslník ve střetu řekl „jednej sama“
     */
    public static function written(Company $company, string $kind, string $scopeType, string $scopeId, array $params, array $settles = []): string
    {
        $row = [...self::row($company, self::identity($company), $kind, 'Dohoda z přípravy testu.', '[2026-01-01 00:00+00,)', $scopeType, $scopeId), 'params' => json_encode($params), 'settles' => json_encode($settles)];
        self::run($company, new InsertRow('rule_versions', $row));

        return $row['id'];
    }

    /** Akce za firmu (systém), třeba testovací zápis řádku. */
    public static function run(Company $company, Action $action): Result
    {
        return CompanyActions::run($company, $action);
    }

    /**
     * Surový řádek verze pro zápis mimo akci dohod (testy databázových pojistek).
     *
     * @return array<string, mixed>
     */
    public static function row(Company $company, string $ruleId, string $kind, string $sentence, string $validDuring, string $scopeType = 'company', ?string $scopeId = null): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'company_id' => $company->id,
            'rule_id' => $ruleId,
            'kind' => $kind,
            'params' => $kind === 'never_initiate' ? '{"forbids": true}' : '{}',
            'scope_type' => $scopeType,
            'scope_id' => $scopeId ?? $company->id,
            'canonical_sentence' => $sentence,
            'origin' => 'sentence',
            'confirmed_by' => (string) Str::uuid7(),
            'confirmed_at' => now(),
            'valid_during' => $validDuring,
        ];
    }

    /** Cíl dohody: zákazník firmy. */
    public static function customer(string $personId): EntityRef
    {
        return Person::ref($personId);
    }

    /** Cíl dohod entity `$of` ve firmě; bez entity jen firma. */
    public static function target(Company $company, ?EntityRef $of = null): RuleTarget
    {
        return CompanyContext::run($company->id, fn () => app(RuleTargets::class)->of($of));
    }

    /** Zákaz, který drží zprávu oblasti `$area` (téma z kódu; `null` = neví se, o čem je), kterou Bára zahajuje člověku `$personId`; `null`, když ji zákaz nedrží. */
    public static function ban(Company $company, string $personId, ?string $area): ?RuleInEffect
    {
        return self::decide($company, self::initiatedMessage($area, $area, true, $personId))->denial()?->rule;
    }

    /** Úkon s oblastí, který jen mění stav ve firmě a týká se zákazníka `$customerId` (bez něj jen firmy). */
    public static function ofArea(string $area, ?string $customerId, bool $needsSignedAgreement = false): Act
    {
        return new Act(Effect::Internal, Initiator::Assistant, $area, [], self::people($customerId, []), $needsSignedAgreement);
    }

    /**
     * Zpráva, kterou Bára zahajuje sama: zákazníkovi `$customerId`, vedle něj lidem `$others`, o zakázce `$jobId`.
     *
     * @param  list<string>  $others
     */
    public static function initiatedMessage(?string $area, ?string $topic, bool $topicTrusted, ?string $customerId, array $others = [], ?string $jobId = null, bool $needsSignedAgreement = false, Certainty $certainty = Certainty::Exact, ?Consent $consent = null): Act
    {
        return new Act(
            Effect::Outward,
            Initiator::Assistant,
            $area,
            $topic === null ? [] : [new Topic($topic, $topicTrusted)],
            [...self::people($customerId, $others, $certainty), ...($jobId === null ? [] : [new Target(Job::ref($jobId), Relation::Subject)])],
            $needsSignedAgreement,
            $consent,
        );
    }

    /**
     * Bářina odpověď zákazníkovi.
     *
     * @param  list<string>  $others
     */
    public static function reply(?string $customerId, array $others = []): Act
    {
        return new Act(Effect::Outward, Initiator::Customer, null, [], self::people($customerId, $others));
    }

    public static function decide(Company $company, Act $act): Decision
    {
        return CompanyContext::run($company->id, fn (): Decision => app(Authorization::class)->decide($act));
    }

    /**
     * @param  list<string>  $others
     * @return list<Target>
     */
    private static function people(?string $customerId, array $others, Certainty $certainty = Certainty::Exact): array
    {
        return array_map(
            fn (string $id, int $at): Target => new Target(Person::ref($id), $at === 0 ? Relation::Recipient : Relation::Subject, $certainty),
            $people = [...$others, ...($customerId === null ? [] : [$customerId])],
            array_keys($people),
        );
    }

    /** Člověk, o jehož cíli dohoda v důvodu mluví (u zakázky její zákazník); `null` u cíle bez člověka. */
    public static function person(Reason $reason): ?string
    {
        return $reason->target->scopesOf(Person::ENTITY)[0] ?? null;
    }

    public static function tradesman(Company $company): Actor
    {
        return Actor::tradesman($company->id, (string) Str::uuid7());
    }

    public static function inEffect(Company $company, string $kind, ?EntityRef $of = null, ?CarbonInterface $at = null): ?RuleInEffect
    {
        return CompanyContext::run($company->id, fn () => app(RulesInEffect::class)->of($kind, app(RuleTargets::class)->of($of), $at));
    }

    /**
     * Všechny dohody druhu, které pro cíl platí ({@see RulesInEffect::all()}), jako `[rozsah, věta, zdroj]`.
     *
     * @return list<array{0: string|null, 1: string, 2: string}>
     */
    public static function allInEffect(Company $company, string $kind, ?EntityRef $of = null): array
    {
        return CompanyContext::run($company->id, fn () => array_map(
            fn (RuleInEffect $rule) => [$rule->scopeType, $rule->sentence, $rule->source->value],
            app(RulesInEffect::class)->all($kind, app(RuleTargets::class)->of($of)),
        ));
    }

    /**
     * Verze dohody s rozloženou platností.
     *
     * @return object{id: string, rule_id: string, kind: string, canonical_sentence: string, supersedes_id: string|null, valid_from: string, valid_until: string|null}
     */
    public static function version(Company $company, string $id): object
    {
        /** @var object{id: string, rule_id: string, kind: string, canonical_sentence: string, supersedes_id: string|null, valid_from: string, valid_until: string|null} */
        return CompanyContext::run($company->id, fn () => DB::selectOne(
            'select id, rule_id, kind, canonical_sentence, supersedes_id, lower(valid_during) as valid_from, upper(valid_during) as valid_until from rule_versions where id = ?',
            [$id],
        ));
    }

    /**
     * Uložený řádek verze, jak je v databázi.
     *
     * @return array<string, mixed>
     */
    public static function stored(Company $company, string $id): array
    {
        return (array) CompanyContext::run($company->id, fn () => DB::table('rule_versions')->where('id', $id)->first());
    }

    /**
     * ID platných dohod z výpisu `propose_rule` (obal se zdrojem před pokynem nahradit), jak je model dostal.
     *
     * @return list<string>
     */
    public static function listed(string $result): array
    {
        return array_column(json_decode(explode("\n\n", $result, 2)[0], true, flags: JSON_THROW_ON_ERROR)['body']['in_force'], 'id');
    }

    public static function count(Company $company, string $table = 'rule_versions'): int
    {
        return CompanyActions::count($company, $table);
    }
}
