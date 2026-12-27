<?php

namespace App\Domain\Rules\Kinds\Autonomy;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\ChangesNothing;
use App\Domain\Rules\Kinds\DefaultsInCode;
use App\Domain\Rules\Kinds\HoldsBackAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\Kinds\ProvenByApprovals;
use App\Domain\Rules\Kinds\ProvidesDefaults;
use App\Domain\Rules\Kinds\RequiresSignedConsent;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\Group\GroupScopeType;
use App\Domain\Rules\Scopes\Job\JobScopeType;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use App\Domain\Rules\Scopes\Role\RoleScopeType;
use App\Domain\Rules\Scopes\ScopeType;
use LogicException;

/**
 * Samostatnost (ADR 0044, #1446, druh vynucený kódem): kolik smí parťák sám v oblasti (`appointments`, `money`,
 * `invoice_facts`, `messages`, `message_receipts`, `accountant_pack`, `quote_follow_ups`, `papers`) na rozsahu. Zakladatel 5. 12. 2026: „ber to tak, ze kazda akce je i autoriazce dohoda. tzn muze to
 * uziovatel zakazat“ a „vse je dohoda my jen dodame defaulty“. Co dohoda říká o úkonu, čte rozhodnutí dohod ({@see AutonomyJudge}).
 *
 * Parametry: `level` ({@see self::LEVELS}: zeptá se, udělá a dá vědět, sama) a volitelně oblast; bez oblasti dohoda
 * platí pro všechny. Oblast se ukládá jako `topic`, protože `EXCLUDE` (`rule_version_topic()`) drží na rozsahu jednu
 * dohodu v každé oblasti a pro koho platí, rozhoduje nejkonkrétnější vrstva, která se na oblast vztahuje
 * ({@see AreaAgreements}). Z věty ji Bára posílá jako `area` (jméno `topic` nese už „nikdy nezahajuj“ a dva
 * druhy se stejným parametrem `propose_rule` nepustí). Bez dohody se parťák zeptá. Dohoda na rozsahu
 * zakázky řídí úkon o ní (ADR 0051, scénář 15). Úkon, který zakázku nenese (brána se ptá podle zákazníka), se řídí
 * nejpřísnější dohodou otevřených zakázek zákazníka a povolení na zakázce nepoužije; z věty proto Bára na zakázce
 * navrhne jen „zeptej se“ ({@see self::unproposable()}).
 *
 * `alone` povolí úkon stejně jako `do_and_tell`: podržení termínu z brány dá řemeslníkovi vědět vždy. Rozlišuje je oznámení
 * o zprávě zákazníkovi, kterou Bára zahájila sama, vlastním textem (#2023) i šablonou (#56): při `alone`
 * oznámení nedostane, jinak ano ({@see AutonomyJudge}).
 */
final readonly class AutonomyKind implements ChangesNothing, DefaultsInCode, HoldsBackAgreements, ProvenByApprovals, ProvidesDefaults, RequiresSignedConsent
{
    public const string NAME = 'autonomy';

    /** Proč Bára z věty nenavrhne povolení jen pro jednu zakázku ({@see self::unproposable()}). TODO(#746): text pro model bez evalu. */
    public const string ALLOW_ON_JOB = 'povolení jen pro jednu zakázku zatím neumím: u úkonů, kde zakázku neznám, by ses ptala dál. U jedné zakázky jde domluvit jen „zeptej se“. Řekni to řemeslníkovi.';

    public const string ASK = 'ask';

    public const string DO_AND_TELL = 'do_and_tell';

    public const string ALONE = 'alone';

    public const array LEVELS = [self::ASK, self::DO_AND_TELL, self::ALONE];

    /** Úroveň bez dohody pro přehled ({@see AutonomyRules}) i kartu ukončení dohody ({@see self::withoutAgreement()}); rozhodnutí o úkonu bez dohody říká `Decision::withoutAgreement()`. */
    public const string WITHOUT_AGREEMENT = self::ASK;

    /** Oblast, jejíž dohoda pouští zprávy, které Bára píše vlastními slovy (#2023). */
    private const string OWN_TEXTS = 'messages';

    /** Věta podle úrovně; `%s` je „ve věcech o termínech“ nebo „ve všem“. TODO(#746): texty bez evalu. */
    private const array SENTENCES = [
        self::ASK => '%s se nejdřív zeptej.',
        self::DO_AND_TELL => '%s jednej sama a dej vědět.',
        self::ALONE => '%s jednej sama.',
    ];

    public function __construct(private MessageAreas $areas, private ActionAreas $actions) {}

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
        return [CompanyScopeType::NAME, RoleScopeType::NAME, GroupScopeType::NAME, PersonScopeType::NAME, JobScopeType::NAME];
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
            'level' => ['type' => 'string', 'enum' => self::LEVELS, 'description' => 'autonomy: ask = úkon před provedením schválí řemeslník; do_and_tell = uděláš sama a dáš vědět; alone = uděláš sama.'],
            'area' => ['type' => 'string', 'enum' => $this->areas->names(), 'description' => 'autonomy: jen jedna oblast; když věta oblast neříká, vynech (platí pro všechny).'],
        ];
    }

    /** Kanonická věta z ověřených parametrů: „Ve věcech o termínech jednej sama a dej vědět.“ */
    public function sentence(array $params): string
    {
        $topic = AreaAgreements::topicOf($params);
        $level = self::levelOf($params);
        $about = $topic === null ? null : (self::grants($level) ? $this->areas->autonomyAbout($topic) : $this->areas->askingAbout($topic));
        $where = $topic === null ? 'Ve všem' : 'Ve věcech '.($about ?? throw new LogicException("Oblast {$topic} není v seznamu."));

        return sprintf(self::SENTENCES[$level], $where);
    }

    public function fallback(): ?string
    {
        return null;
    }

    /** Bez dohody se Bára zeptá; úroveň, která by jednat dovolila, by řekla větou. */
    public function withoutAgreement(): ?string
    {
        return self::grants(self::WITHOUT_AGREEMENT) ? $this->sentence(['level' => self::WITHOUT_AGREEMENT]) : null;
    }

    public function stacks(): bool
    {
        return false;
    }

    /** Popis druhu v katalogu `propose_rule`. TODO(#746): změna textu pro model bez evalu. */
    public function guide(): string
    {
        return 'Kolik smíš udělat sama bez ptaní (level) v jedné oblasti (area: '
            .$this->areas->described($this->areas->names())
            .') nebo ve všem. Patří sem i „na tohle se mě vždycky zeptej“. Tvých odpovědí na zprávy zákazníků se samostatnost netýká, ty řídí customer_replies.';
    }

    /**
     * Nová firma: ve věcech o termínech jedná sama a dá vědět, pro celou firmu (#1791; zakladatel 5. 12. 2026
     * „DELAME AUTONOM,NIOHO ASISTENTA HALO, NE VSUDE BUDE POTVRZENI“ a k termínu z volných časů „Sama všude
     * (Doporučeno)“). Stejně v úzké oblasti částky a splatnosti vystavené faktury v odpovědi zákazníkovi (#1930;
     * zakladatel 11. 12. 2026: „Vlastní úzká dohoda o fakturách (Doporučeno)“) a ve zprávách, které Bára zákazníkovi
     * zahajuje sama vlastními slovy (#2023; zakladatel 5. 12. 2026 „kazda akce je i autoriazce dohoda. tzn muze to
     * uziovatel zakazat“, úroveň rozhodl orchestrátor 14. 12. 2026; šablony zpráv dohoda nepouští, zakladatel 14. 12. 2026
     * „Jen vlastní zprávy Báry (Doporučeno)“) a v připomínání nabídek, na které zákazník nereagoval (#56; zakladatel
     * 17. 12. 2026: „Obojí řídí dohoda (Doporučeno)“, nabídku „sama a dá vědět“) a v potvrzení, že zprávu od
     * zákazníka předala (#56; zakladatel 25. 12. 2026: „Ano, takto (Doporučeno)“). Peníze výchozí dohodu nemají, Bára se v nich zeptá.
     * Na poslání dokumentu zákazníkovi se ptá podle viditelné dohody, kterou jde změnit (#2288; zakladatel 23. 12. 2026:
     * „Napřed karta, dohodou lze povolit (Doporučeno)“).
     */
    public function defaults(): array
    {
        $levels = ['appointments' => self::DO_AND_TELL, 'invoice_facts' => self::DO_AND_TELL, self::OWN_TEXTS => self::DO_AND_TELL, 'message_receipts' => self::DO_AND_TELL, 'quote_follow_ups' => self::DO_AND_TELL, 'papers' => self::ASK];

        return array_map(
            fn (string $area, string $level) => ['scope_type' => CompanyScopeType::NAME, 'params' => ['level' => $level, 'area' => $area]],
            array_keys($levels),
            $levels,
        );
    }

    /**
     * Povolení v oblasti, která podpis chce (peníze, {@see MessageAreas::autonomySigned()}), i povolení „ve všem“, protože
     * takovou oblast pokrývá (#1617). Návrat na „zeptej se“ samostatnost bere, podpis nechce.
     */
    public function requiresSignature(array $params): bool
    {
        $area = AreaAgreements::topicOf($params);

        return self::grants(self::levelOf($params))
            && array_any($area === null ? $this->areas->names() : [$area], fn (string $name) => $this->areas->autonomySigned($name));
    }

    /**
     * „Zeptej se“ v kterékoli oblasti drží zprávy, které Bára v ní píše vlastními slovy a které by pustila dohoda o
     * zprávách: kde se kříží, platí přísnější ({@see AutonomyRules::governing()}). Povolení nedrží nic.
     */
    public function heldTopic(array $params): ?string
    {
        return self::grants(self::levelOf($params)) ? null : self::OWN_TEXTS;
    }

    /**
     * Povolení jen pro jednu zakázku Bára z věty nenabízí: úkon z brány zakázku nenese a u nejistého rozsahu se povolení
     * užšího rozsahu nepoužije (ADR 0051, invariant 2), takže by se ptala dál.
     */
    public function unproposable(array $params, ScopeType $scope): ?string
    {
        return $scope->name() === JobScopeType::NAME && self::grants(self::levelOf($params))
            ? self::ALLOW_ON_JOB
            : null;
    }

    /**
     * Návrhy schválené za sebou doloží jen „udělej a dej vědět“ v jedné oblasti (#264; zakladatel: „Po oblastech, Bára
     * si řekne s důkazem“, 23. 12. 2026: „Jen „udělej a dej vědět“ (Doporučeno)“): „sama bez oznámení“ si nastaví jen
     * řemeslník, „ve všem“ ani návrat na „zeptej se“ se schváleními doložit nedá.
     */
    public function approvedArea(array $params): ?string
    {
        return self::levelOf($params) === self::DO_AND_TELL ? AreaAgreements::topicOf($params) : null;
    }

    public function provable(): string
    {
        return 'úroveň '.self::DO_AND_TELL.' („udělej a dej vědět“) v jedné oblasti (area); úroveň '.self::ALONE.', všechny oblasti naráz ani '.self::ASK.' ne';
    }

    /**
     * Nic nezmění „zeptej se“, když na rozsahu ani obecněji v té oblasti neplatí ani nečeká dohoda, podle které by Bára
     * jednala sama (bez dohody se zeptá i tak). „Zeptej se“ v kterékoli jiné oblasti změní i dohodu o zprávách, ať platí na
     * jakémkoli rozsahu, protože drží i zprávy vlastními slovy ({@see self::heldTopic()}, #1617). Nic nezmění ani úroveň, která jednat dovolí, v oblasti, kterou žádný typ
     * úkonu nedeklaruje ({@see ActionAreas::declared()}): brána by se ptala dál (review #1804 S1).
     * TODO(#746): změna textu pro model bez evalu.
     */
    public function unchanged(array $params, int $specificity, array $agreements): ?string
    {
        $area = AreaAgreements::topicOf($params);
        if (self::grants(self::levelOf($params))) {
            $declared = $this->actions->declared();

            return ($area === null ? $declared === [] : ! in_array($area, $declared, true))
                ? 'v té oblasti zatím žádný úkon samostatnost nemá, takže by ses ptala dál jako dosud'
                : null;
        }
        $held = $this->heldTopic($params);
        $grants = fn (array $agreement) => self::grants(self::levelOf($agreement));

        return array_any(AreaAgreements::related($area, $this->areas), fn (?string $each): bool => AreaAgreements::anyChanged($agreements, $each, $specificity, $grants))
            || ($area !== $held && AreaAgreements::anyChanged($agreements, $held, PHP_INT_MAX, $grants))
            ? null
            : 'žádná dohoda, podle které bys jednala sama, pro ten rozsah neplatí ani nečeká na kartě; bez dohody se zeptáš i tak';
    }

    /**
     * Stejná oblast (i obě bez oblasti) se nahrazuje. Nová dohoda bez oblasti, která starší dohodě s oblastí dává
     * jinou úroveň, jí odporuje, a stejně nová dohoda o širší oblasti: „u peněz se ptej“ ukončí dřívější „nabídky
     * připomínej sama“, karta to řekne (#56; zakladatel 25. 12. 2026: „Ano, platí i pro připomenutí (Doporučeno)“).
     * Ostatní platí vedle sebe.
     */
    public function relation(array $new, array $old): ?AgreementRelation
    {
        return AreaAgreements::relation($new, $old, 'level', $this->areas);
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
}
