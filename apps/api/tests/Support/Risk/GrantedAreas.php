<?php

namespace Tests\Support\Risk;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Actions\Targets\Effect;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\ScopeCustomer;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\Rules;

/**
 * Povolení oblastí v testu místo samostatnosti (#58) a dohod (#194): `$granted` řekne, jestli
 * řemeslník parťákovi oblast povolil, `$onlyFor` rozsah (jen pro jednoho zákazníka, `null` = pro
 * všechny), `$onlyType` typ akce (jen pro jeden typ, `null` = pro všechny). `$asked` si pamatuje, na které typy se brána ptala, `$scopes` pro kterého zákazníka.
 * Akci výslovně bez oblasti ({@see WithoutArea}) nepovolí, stejně jako skutečné dohody.
 * Povolí-li úkon ven (zprávu zákazníkovi), dohodu, kterou zastupuje, i zapíše: fronta se na ni před odesláním ptá znovu
 * a zprávu bez ní nepustí (#2537). O vlastním textu Báry rozhodují jen skutečné dohody ({@see Rules::messagesDefault()}).
 */
final class GrantedAreas implements AreaPermissions
{
    public static bool $granted = false;

    public static ?string $onlyFor = null;

    public static ?string $onlyType = null;

    /** @var list<string> */
    public static array $asked = [];

    /** @var list<string|null> */
    public static array $scopes = [];

    public static function install(bool $granted = false, ?string $onlyFor = null, ?string $onlyType = null): void
    {
        self::$granted = $granted;
        self::$onlyFor = $onlyFor;
        self::$onlyType = $onlyType;
        self::$asked = [];
        self::$scopes = [];
        app()->bind(AreaPermissions::class, self::class);
    }

    public function granted(Actor $actor, string $type, array $targets, Effect $effect = Effect::Internal): bool
    {
        // Zákazník, o kterém brána rozhoduje: člověk mezi cíli úkonu, u jiného cíle (zakázka) jeho zákazník z databáze.
        $target = $targets[0] ?? null;
        $personId = $target === null || $target->entity->type === Person::ENTITY ? $target?->entity->id : CompanyContext::run((string) $actor->companyId, fn (): ?string => app(ScopeCustomer::class)->of($target->entity->type, $target->entity->id));
        self::$asked[] = $type;
        self::$scopes[] = $personId;

        $granted = self::$granted && ! is_a($type, WithoutArea::class, true) && (self::$onlyFor === null || self::$onlyFor === $personId) && (self::$onlyType === null || self::$onlyType === $type);
        $area = $effect === Effect::Outward && is_a($type, TemplateArea::class, true) ? app(TemplateAreas::class)->ofClass($type)?->name() : null;
        if ($granted && $area !== null && $actor->companyId !== null) {
            self::agreed($actor->companyId, $area);
        }

        return $granted;
    }

    /** Platná dohoda „jednej sama“ v oblasti `$area` na rozsahu, pro který fake povoluje; jednou. */
    private static function agreed(string $companyId, string $area): void
    {
        [$scope, $id] = self::$onlyFor === null ? ['company', $companyId] : [Person::ENTITY, self::$onlyFor];
        $stands = CompanyContext::run($companyId, fn () => app(RulesInEffect::class)->onScope('autonomy', $scope, $id));
        if (! array_any($stands, fn (RuleInEffect $rule): bool => ($rule->params['topic'] ?? $rule->params['area'] ?? null) === $area)) {
            Rules::written(Companies::find($companyId), 'autonomy', $scope, $id, ['level' => 'act', 'topic' => $area]);
        }
    }
}
