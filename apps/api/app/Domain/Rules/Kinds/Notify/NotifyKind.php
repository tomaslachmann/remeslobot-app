<?php

namespace App\Domain\Rules\Kinds\Notify;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\People\Person;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Kinds\Activity\ActivityOnCard;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\ChangesNothing;
use App\Domain\Rules\Kinds\DefaultsInCode;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\Kinds\ParamsFromSentence;
use App\Domain\Rules\Kinds\SpokenOnCard;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\Group\GroupScopeType;
use App\Domain\Rules\Scopes\Role\RoleScopeType;
use App\Domain\Rules\Scopes\ScopeType;
use App\Domain\Users\Gender\AccountGender;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Komunikace (ADR 0051, #2537, druh vynucený kódem): má Bára řemeslníka kvůli úkonu v oblasti vyrušit? Samostatnost
 * a komunikace jsou nezávislé: „jednej sama“ neznamená „neříkej mi to“, ticho je jen výslovná dohoda tohoto druhu.
 * Co dohoda říká o úkonu, čte rozhodnutí dohod ({@see NotifyJudge}); v etapě 2 se podle ní řídí jen oznámení po
 * provedeném úkonu (karty, souhrny a push etapa 4).
 *
 * Parametry: `mode` ({@see Inform}: `alert` dá vědět, `quiet` neruší, `log` jen deník) a volitelně oblast; bez oblasti
 * dohoda platí pro všechny. Oblast se ukládá jako `topic` jako u samostatnosti, takže na rozsahu platí v každé oblasti
 * jedna dohoda (`EXCLUDE` nad `rule_version_topic()`). Z věty ji Bára posílá jako `about` (jména `area` a `topic` nesou jiné druhy a dva druhy se stejným parametrem `propose_rule` nepustí). Bez dohody dá Bára vědět.
 *
 * Zúžení `initiated_only`: dohoda platí jen pro oznámení o zprávě zákazníkovi, kterou Bára zahájila sama (šablona,
 * vlastní text). Úkonů z brány se netýká. Vzniklo převodem úrovně „sama“ (ADR 0051, Převod `alone`).
 */
final readonly class NotifyKind implements ChangesNothing, DefaultsInCode, ParamsFromSentence, SpokenOnCard
{
    public const string NAME = 'notify';

    private const string INITIATED_ONLY = 'initiated_only';

    /**
     * Konec věty podle hodnoty (zakladatel 27. 12. 2026: „Schvaluji (Recommended)“); `%s` je „sám“ nebo „sama“ podle
     * rodu účtu řemeslníka ({@see self::speaker()}).
     */
    private const array ENDINGS = [
        'alert' => 'mi dávej vědět.',
        'quiet' => 'mě neruš, podívám se %s.',
        'log' => 'mi nedávej vědět.',
    ];

    /**
     * Hodnoty, které Bára smí navrhnout. „Neruš“ ne: do etapy 4 (#2539) se chová jako „nedávej vědět“ (zakladatel
     * 27. 12. 2026: „Nenabízet do etapy 4 (Recommended)“). Druh ji zná dál, zápis mimo návrh Báry ji přijme.
     */
    private const array PROPOSABLE = ['alert', 'log'];

    /** TODO(#746): text pro model bez evalu. */
    private const string QUIET_NOT_YET = 'ztišit oznámení a nechat si je v aplikaci zatím neumíš. Řekni řemeslníkovi, že o tom buď dáváš vědět, nebo nedáváš vědět, a zeptej se, co z toho chce.';

    /** Začátek věty dohody bez oblasti a bez zúžení. */
    private const array EVERYTHING = ['alert' => 'O všem', 'quiet' => 'Ničím', 'log' => 'O ničem'];

    /** Začátek věty zúžené dohody bez oblasti, až po sloveso jako {@see MessageAreas::notifyInitiatedAbout()}. */
    private const string INITIATED = 'o zprávách, které zákazníkům píšeš';

    public function __construct(private MessageAreas $areas, private AssistantPersonas $personas, private ActivityOnCard $activity) {}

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
        return [CompanyScopeType::NAME, RoleScopeType::NAME, GroupScopeType::NAME, Person::ENTITY];
    }

    public function params(array $params): array
    {
        $area = $params['about'] ?? $params['topic'] ?? null;
        $mode = $params['mode'] ?? null;
        $narrowed = $params[self::INITIATED_ONLY] ?? false;
        $extra = array_diff(array_keys($params), ['mode', 'about', 'topic', self::INITIATED_ONLY]);
        if ($extra !== [] || (isset($params['about']) && isset($params['topic'])) || ! is_string($mode) || Inform::tryFrom($mode) === null
            || ! is_bool($narrowed) || ($area !== null && ! in_array($area, $this->areas->names(), true))) {
            throw new Rejection('invalid_rule_params', 'Dohoda o komunikaci potřebuje `mode` ('.implode(', ', array_column(Inform::cases(), 'value')).'), volitelně oblast ('.implode(', ', $this->areas->names()).') a volitelně `initiated_only` (ano/ne).');
        }

        return ['mode' => $mode, ...($area === null ? [] : ['topic' => $area]), ...($narrowed ? [self::INITIATED_ONLY => true] : [])];
    }

    /** TODO(#746): změna textu pro model bez evalu. */
    public function paramsSchema(): array
    {
        return [
            'mode' => ['type' => 'string', 'enum' => self::PROPOSABLE, 'description' => 'notify: alert = dáš řemeslníkovi vědět; log = nedáváš vědět, zůstane jen záznam. Nic mezi tím zatím neumíš.'],
            'about' => ['type' => 'string', 'enum' => $this->areas->names(), 'description' => 'notify: jen jedna oblast; když věta oblast neříká, vynech (platí pro všechny).'],
            self::INITIATED_ONLY => ['type' => 'boolean', 'description' => 'notify: true = dohoda je jen o zprávách zákazníkům, které zahajuješ sama; jinak vynech.'],
        ];
    }

    /**
     * Kanonická věta z ověřených parametrů: „O termínech mi nedávej vědět.“, se zúžením „O zprávách o termínech, které
     * zákazníkům píšeš sama, mi nedávej vědět.“ (rod podle parťáka firmy). Skládá se při zápisu ve firmě z kontextu.
     * O čem dohoda je, říká oblast ({@see MessageAreas::notifyAbout()}, {@see MessageAreas::notifyInitiatedAbout()}).
     */
    public function sentence(array $params): string
    {
        $mode = self::modeOf($params)->value;
        $topic = AreaAgreements::topicOf($params);
        if (self::initiatedOnly($params)) {
            $about = $topic === null ? self::INITIATED : ($this->areas->notifyInitiatedAbout($topic) ?? throw new LogicException("Oblast {$topic} není v seznamu."));
            $alone = $this->personas->of(CompanyContext::active())->gender->pick('sama', 'sám');

            return ucfirst($about)." {$alone}, ".$this->ending($mode);
        }
        $about = $topic === null ? self::EVERYTHING[$mode] : ($this->areas->notifyAbout($topic) ?? throw new LogicException("Oblast {$topic} není v seznamu."));

        return ucfirst($about).' '.$this->ending($mode);
    }

    private function ending(string $mode): string
    {
        return $mode === Inform::Quiet->value ? sprintf(self::ENDINGS[$mode], $this->speaker()) : self::ENDINGS[$mode];
    }

    /**
     * „Sám“, nebo „sama“: věta je řemeslníkova, rod je rod jeho účtu (zakladatel 27. 12. 2026: „Mame gender u accountu“).
     * Dohoda patří firmě, ne jednomu účtu: „sama“ je, jen když jsou všichni aktivní členové firmy ženy; bez vyplněného
     * rodu a ve smíšené firmě zůstává schválené „sám“. Z jména se nic nedomýšlí (ADR 0041).
     */
    private function speaker(): string
    {
        $members = Membership::activeUserIds();
        $genders = TradesmanProfile::accountGenders($members);

        return $members !== [] && count($genders) === count($members) && ! in_array(AccountGender::Male, $genders, true) ? 'sama' : 'sám';
    }

    public function fallback(): ?string
    {
        return null;
    }

    /** Bez dohody dá Bára vědět o všem. */
    public function withoutAgreement(array $params): string
    {
        return $this->sentence(['mode' => Inform::Alert->value]);
    }

    public function stacks(): bool
    {
        return false;
    }

    /** Popis druhu v katalogu `propose_rule`. TODO(#746): změna textu pro model bez evalu. */
    public function guide(): string
    {
        return 'Jestli máš řemeslníkovi dávat vědět o tom, co jsi udělala sama (mode), v jedné oblasti (about: '
            .implode(', ', array_map(fn (string $area) => "{$area} = {$this->areas->notifyAbout($area)}", $this->areas->names()))
            .') nebo ve všem. Neříká, co smíš udělat sama: to řídí autonomy.';
    }

    /** Jen „nedávej vědět“ o všem v oblasti: zúžená dohoda a „neruš“ znamenají něco jiného. */
    public function spoken(array $params, array $card, TradesmanAddress $address): ?string
    {
        return self::modeOf($params) === Inform::Log && ! self::initiatedOnly($params) ? $this->activity->of(AreaAgreements::topicOf($params), $card)?->staysSilent($address) : null;
    }

    public function unproposable(array $params, ScopeType $scope): ?string
    {
        return ($params['mode'] ?? null) === Inform::Quiet->value ? self::QUIET_NOT_YET : null;
    }

    /**
     * Stejná oblast (i obě bez oblasti) se nahrazuje. Nová dohoda bez oblasti nebo o širší oblasti, která starší dohodě
     * dává jinou hodnotu, jí odporuje a ukončí ji; ostatní platí vedle sebe ({@see AreaAgreements::relation()}).
     */
    public function relation(array $new, array $old): ?AgreementRelation
    {
        return AreaAgreements::relation($new, $old, 'mode', $this->areas);
    }

    /** „Dávej vědět“ nic nezmění, když na rozsahu ani obecněji o té oblasti neplatí ani nečeká dohoda, která by ztišila. */
    public function unchanged(array $params, int $specificity, array $agreements): ?string
    {
        $quiets = fn (array $agreement): bool => self::modeOf($agreement) !== Inform::Alert;

        return self::modeOf($params) !== Inform::Alert
            || array_any(AreaAgreements::related(AreaAgreements::topicOf($params), $this->areas), fn (?string $area): bool => AreaAgreements::anyChanged($agreements, $area, $specificity, $quiets))
            ? null
            : 'vědět o tom dáváš už teď';
    }

    /**
     * Hodnota dohody; neznámá (nemá nastat, `params()` ji ověří) je „dej vědět“, aby ticho nevzniklo omylem.
     *
     * @param  array<mixed>  $params
     */
    public static function modeOf(array $params): Inform
    {
        $mode = $params['mode'] ?? null;

        return (is_string($mode) ? Inform::tryFrom($mode) : null) ?? Inform::Alert;
    }

    /**
     * Platí dohoda jen pro zprávy zákazníkům, které Bára zahájila sama?
     *
     * @param  array<mixed>  $params
     */
    public static function initiatedOnly(array $params): bool
    {
        return ($params[self::INITIATED_ONLY] ?? null) === true;
    }
}
