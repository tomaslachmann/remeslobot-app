<?php

namespace Tests\Support;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\AgreeSignedRule;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleTarget;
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
    ): Result {
        $rule = new AgreeRule($kind, $scopeType, $scopeId, $sentence, $origin, $params, supersedes: $supersedes);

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
    public static function customer(string $personId): RuleTarget
    {
        return new RuleTarget($personId, roles: [PersonRole::Customer]);
    }

    public static function tradesman(Company $company): Actor
    {
        return Actor::tradesman($company->id, (string) Str::uuid7());
    }

    public static function inEffect(Company $company, string $kind, RuleTarget $target, ?CarbonInterface $at = null): ?RuleInEffect
    {
        return CompanyContext::run($company->id, fn () => app(RulesInEffect::class)->of($kind, $target, $at));
    }

    /**
     * Všechny dohody druhu, které pro cíl platí ({@see RulesInEffect::all()}), jako `[rozsah, věta, zdroj]`.
     *
     * @return list<array{0: string|null, 1: string, 2: string}>
     */
    public static function allInEffect(Company $company, string $kind, RuleTarget $target): array
    {
        return CompanyContext::run($company->id, fn () => array_map(
            fn (RuleInEffect $rule) => [$rule->scopeType, $rule->sentence, $rule->source->value],
            app(RulesInEffect::class)->all($kind, $target),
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
