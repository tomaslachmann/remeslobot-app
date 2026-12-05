<?php

namespace App\Domain\Rules\Kinds\Autonomy;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\ChangesNothing;
use App\Domain\Rules\Kinds\NeverInitiate\MessageAreas;
use App\Domain\Rules\Kinds\ParamsFromSentence;
use App\Domain\Rules\Kinds\ProvidesDefaults;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\Group\GroupScopeType;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use App\Domain\Rules\Scopes\Role\RoleScopeType;
use App\Domain\Rules\Scopes\ScopeType;
use LogicException;

/**
 * Samostatnost (ADR 0044, #1446, druh vynucený kódem): kolik smí parťák sám v oblasti (`appointments`, `money`,
 * `messages`) na rozsahu. Zakladatel 5. 12. 2026: „ber to tak, ze kazda akce je i autoriazce dohoda. tzn muze to
 * uziovatel zakazat“ a „vse je dohoda my jen dodame defaulty“. Povolení z dohod čte brána ({@see AutonomyRules}).
 *
 * Parametry: `level` ({@see self::LEVELS}: zeptá se, udělá a dá vědět, sama) a volitelně oblast; bez oblasti dohoda
 * platí pro všechny. Oblast se ukládá jako `topic`, protože `EXCLUDE` (`rule_version_topic()`) drží na rozsahu jednu
 * dohodu v každé oblasti a pro koho platí, rozhoduje nejkonkrétnější vrstva, která se na oblast vztahuje
 * ({@see RulesInEffect::onTopic()}). Z věty ji Bára posílá jako `area` (jméno `topic` nese už „nikdy nezahajuj“ a dva
 * druhy se stejným parametrem `propose_rule` nepustí). Bez dohody se parťák zeptá. Rozsah zakázky druh nemá: brána se
 * ptá podle zákazníka, ne podle zakázky.
 *
 * `alone` brána zatím povolí stejně jako `do_and_tell`: podržení termínu dá řemeslníkovi vědět vždy.
 */
final readonly class AutonomyKind implements ChangesNothing, ParamsFromSentence, ProvidesDefaults
{
    public const string NAME = 'autonomy';

    public const string ASK = 'ask';

    public const string DO_AND_TELL = 'do_and_tell';

    public const string ALONE = 'alone';

    public const array LEVELS = [self::ASK, self::DO_AND_TELL, self::ALONE];

    /** Věta podle úrovně; `%s` je „ve věcech o termínech“ nebo „ve všem“. TODO(#746): texty bez evalu. */
    private const array SENTENCES = [
        self::ASK => '%s se nejdřív zeptej.',
        self::DO_AND_TELL => '%s jednej sama a dej vědět.',
        self::ALONE => '%s jednej sama.',
    ];

    public function __construct(private MessageAreas $areas) {}

    /** Dává úroveň `$level` parťákovi povolení oblasti? */
    public static function grants(string $level): bool
    {
        return $level !== self::ASK;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function enforced(): bool
    {
        return true;
    }

    public function scopeTypes(): array
    {
        return [CompanyScopeType::NAME, RoleScopeType::NAME, GroupScopeType::NAME, PersonScopeType::NAME];
    }

    public function params(array $params): array
    {
        $area = $params['area'] ?? $params['topic'] ?? null;
        $level = $params['level'] ?? null;
        $extra = array_diff(array_keys($params), ['level', 'area', 'topic']);
        if ($extra !== [] || (isset($params['area']) && isset($params['topic'])) || ! in_array($level, self::LEVELS, true)
            || ($area !== null && ! in_array($area, $this->areas->names(), true))) {
            throw new Rejection('invalid_rule_params', 'Dohoda o samostatnosti potřebuje `level` ('.implode(', ', self::LEVELS).') a volitelně oblast ('.implode(', ', $this->areas->names()).').');
        }

        return $area === null ? ['level' => $level] : ['level' => $level, 'topic' => $area];
    }

    public function paramsSchema(): array
    {
        return [
            'level' => ['type' => 'string', 'enum' => self::LEVELS, 'description' => 'autonomy: ask = než něco uděláš, zeptáš se; do_and_tell = uděláš sama a dáš vědět; alone = uděláš sama.'],
            'area' => ['type' => 'string', 'enum' => $this->areas->names(), 'description' => 'autonomy: jen jedna oblast; když věta oblast neříká, vynech (platí pro všechny).'],
        ];
    }

    /** Kanonická věta z ověřených parametrů: „Ve věcech o termínech jednej sama a dej vědět.“ */
    public function sentence(array $params): string
    {
        $topic = self::areaOf($params);
        $where = $topic === null ? 'Ve všem' : 'Ve věcech '.($this->areas->about($topic) ?? throw new LogicException("Oblast {$topic} není v seznamu."));

        return sprintf(self::SENTENCES[self::levelOf($params)], $where);
    }

    public function fallback(): ?string
    {
        return null;
    }

    public function stacks(): bool
    {
        return false;
    }

    /** Popis druhu v katalogu `propose_rule`. TODO(#746): změna textu pro model bez evalu. */
    public function guide(): string
    {
        return 'Kolik smíš udělat sama bez ptaní (level) v jedné oblasti (area: '
            .implode(', ', array_map(fn (string $area) => "{$area} = věci {$this->areas->about($area)}", $this->areas->names()))
            .') nebo ve všem. Patří sem i „na tohle se mě vždycky zeptej“.';
    }

    /**
     * Nová firma: ve věcech o termínech jedná sama a dá vědět, pro celou firmu (#1791; zakladatel 5. 12. 2026
     * „DELAME AUTONOM,NIOHO ASISTENTA HALO, NE VSUDE BUDE POTVRZENI“ a k termínu z volných časů „Sama všude
     * (Doporučeno)“). Peníze a zprávy výchozí dohodu nemají, Bára se v nich zeptá.
     */
    public function defaults(): array
    {
        return [['scope_type' => CompanyScopeType::NAME, 'params' => ['level' => self::DO_AND_TELL, 'area' => 'appointments']]];
    }

    public function unproposable(array $params, ScopeType $scope): ?string
    {
        return null;
    }

    /**
     * „Zeptej se“ nic nezmění, když na rozsahu ani obecněji v té oblasti neplatí ani nečeká dohoda, která by Báře
     * dovolila jednat sama: bez dohody se zeptá i tak.
     */
    public function unchanged(array $params, int $specificity, array $agreements): ?string
    {
        if (self::levelOf($params) !== self::ASK) {
            return null;
        }
        $area = self::areaOf($params);
        foreach ($agreements as $agreement) {
            $other = self::areaOf($agreement['params']);
            if (self::grants(self::levelOf($agreement['params'])) && $agreement['specificity'] <= $specificity
                && ($area === null || $other === null || $other === $area)) {
                return null;
            }
        }

        return 'žádná dohoda, podle které by Bára jednala sama, pro ten rozsah neplatí ani nečeká na kartě; bez dohody se zeptá i tak';
    }

    /**
     * Stejná oblast (i obě bez oblasti) se nahrazuje. Nová dohoda bez oblasti, která starší dohodě s oblastí dává
     * jinou úroveň, jí odporuje; ostatní platí vedle sebe.
     */
    public function relation(array $new, array $old): ?AgreementRelation
    {
        $area = self::areaOf($new);
        if ($area === self::areaOf($old)) {
            return AgreementRelation::Replaces;
        }

        return $area === null && ($new['level'] ?? null) !== ($old['level'] ?? null) ? AgreementRelation::Contradicts : null;
    }

    /**
     * Úroveň dohody; neznámá (nemá nastat, `params()` ji ověří) je „zeptá se“, aby povolení nevzniklo omylem.
     *
     * @param  array<mixed>  $params
     */
    public static function levelOf(array $params): string
    {
        $level = $params['level'] ?? null;

        return in_array($level, self::LEVELS, true) ? $level : self::ASK;
    }

    /**
     * Oblast dohody, `null` bez oblasti: z uloženého tvaru (`topic`) i z věty (`area`, jak ho `propose_rule` porovnává
     * s platnými dohodami před ověřením).
     *
     * @param  array<mixed>  $params
     */
    public static function areaOf(array $params): ?string
    {
        $area = $params['topic'] ?? $params['area'] ?? null;

        return is_string($area) ? $area : null;
    }
}
