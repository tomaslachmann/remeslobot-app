<?php

namespace App\Domain\AccessGrants;

use App\Domain\AccessGrants\Events\AccessGrantChanged;
use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\AccessGrants\Kinds\NotUsedYet;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Záznam přístupů (`access_grants`, #77): čtení a jediné místo zápisu stavu. Zapisují ho jen akce
 * v `Actions` a každý zápis jde do logu ({@see AccessGrantChanged}); druh bez řádku je „nic“ (`none`):
 * ještě nenabídnutý ani neudělený.
 */
final class AccessGrants
{
    public const string NONE = 'none';

    public const string OFFERED = 'offered';

    public const string GRANTED = 'granted';

    public const string DECLINED = 'declined';

    public const string REVOKED = 'revoked';

    /**
     * Klid po „Teď ne“ i po odebrání: dva týdny se parťák na týž přístup neptá (spec #1, příběh 19; zakladatel
     * 3. 11. 2026 v #77; po odebrání zakladatel 17. 12. 2026 v PR #2097: „Sloučit, ale Bára smí nabídnout znovu“).
     */
    public const int SNOOZE_DAYS = 14;

    public const string USER_REQUIRED = 'access_user_required';

    /** Stavy, po kterých se parťák {@see SNOOZE_DAYS} dní na přístup neptá. */
    public const array QUIET = [self::DECLINED, self::REVOKED];

    public function __construct(private AccessKinds $kinds) {}

    public const string SCOPE_MEMBER = 'member';

    public const string SCOPE_COMPANY = 'company';

    /**
     * Stav všech druhů pro uživatele `$userId`: přístup telefonu jeho (`member`), přístup firmy společný
     * (`company`, změnit ho může i jiný člen).
     *
     * @return list<array{kind: string, state: string, snoozed_until: string|null, scope: string}>
     */
    public function of(string $userId): array
    {
        return array_map(function (AccessKind $kind) use ($userId): array {
            $holder = $kind->holder($userId);

            return [...self::state($kind->name(), $holder), 'scope' => $holder === null ? self::SCOPE_COMPANY : self::SCOPE_MEMBER];
        }, $this->kinds->all());
    }

    /**
     * Přehled přístupů pro tah řemeslníka `$userId` (#1634, živá zkouška 20. 12. 2026: bez stavu Bára tvrdila, že
     * kontakty nemá, a nevěděla, že jí kalendář chybí): druh → stav a jestli ho teď smí nabídnout. Táž data a týž klid
     * ({@see quiet()}) jako otevřená věc `missing_access` ve složce; nabídnout nejde udělený, čekající ani v klidu.
     *
     * Udělený druh, ze kterého zatím nic nechodí ({@see NotUsedYet}), nese navíc pravdivý fakt `note` (#1635): Báře
     * „povolený“ nestačí, ať netvrdí, že se do kalendáře podívala.
     *
     * @return array<string, array{state: string, can_offer: bool, note?: string}>
     */
    public function overview(string $userId, CarbonImmutable $now): array
    {
        $overview = [];
        foreach ($this->of($userId) as $grant) {
            $offerable = ! in_array($grant['state'], [self::GRANTED, self::OFFERED], true) && ! self::quiet($grant, $now);
            $kind = $this->kinds->get($grant['kind']);
            $overview[$grant['kind']] = ['state' => $grant['state'], 'can_offer' => $offerable];
            if ($grant['state'] === self::GRANTED && $kind instanceof NotUsedYet) {
                $overview[$grant['kind']]['note'] = $kind->note();
            }
        }

        return $overview;
    }

    /**
     * Platí ještě klid po „Teď ne“ nebo po odebrání ({@see SNOOZE_DAYS})? Jedna definice pro přehled i složku.
     *
     * @param  array{snoozed_until: string|null}  $grant  stav z {@see of()} nebo {@see state()}
     */
    public static function quiet(array $grant, CarbonImmutable $now): bool
    {
        return $grant['snoozed_until'] !== null && CarbonImmutable::parse($grant['snoozed_until'])->greaterThan($now);
    }

    /**
     * Stav jednoho druhu u toho, komu patří.
     *
     * @return array{kind: string, state: string, snoozed_until: string|null}
     */
    public static function state(string $kind, ?string $holder): array
    {
        /** @var object{state: string, snoozed_until: string|null}|null $row */
        $row = self::row($kind, $holder)->first(['state', 'snoozed_until']);
        $snoozed = $row?->snoozed_until === null ? null : CarbonImmutable::parse($row->snoozed_until)->utc()->toIso8601ZuluString();

        return ['kind' => $kind, 'state' => $row->state ?? self::NONE, 'snoozed_until' => $snoozed];
    }

    /**
     * Zámek přístupů firmy do konce transakce akce: rozhodnutí podle stavu a zápis jdou bez souběhu
     * (karta a vypínač nad týmž druhem by jinak oba zakládaly řádek). Akce ho bere jako první.
     */
    public static function lock(): void
    {
        TransactionLock::acquire('access_grants', CompanyContext::active());
    }

    /** Kdy se stav druhu naposledy zapsal (UTC, ISO 8601); druh bez řádku `null`. Fakt pro úsudek Báry (#1634). */
    public static function changedAt(string $kind, ?string $holder): ?string
    {
        $at = self::row($kind, $holder)->value('updated_at');

        return is_string($at) ? CarbonImmutable::parse($at)->utc()->toIso8601ZuluString() : null;
    }

    /** Platí ještě klid po „Teď ne“ nebo po odebrání? Odložení nesou jen stavy z {@see QUIET}. */
    public static function snoozed(string $kind, ?string $holder): bool
    {
        return self::row($kind, $holder)->where('snoozed_until', '>', now())->exists();
    }

    /**
     * Zapíše stav druhu (založí řádek, nebo přepíše dosavadní) a vrátí ho. Odložení nesou jen stavy z {@see QUIET}.
     *
     * @return array{kind: string, state: string, snoozed_until: string|null}
     */
    public static function write(ActionContext $context, string $kind, ?string $holder, string $state): array
    {
        $snoozedUntil = in_array($state, self::QUIET, true) ? now()->addDays(self::SNOOZE_DAYS) : null;
        $values = ['state' => $state, 'snoozed_until' => $snoozedUntil, 'updated_at' => now()];
        $id = self::row($kind, $holder)->value('id');
        if (is_string($id)) {
            self::row($kind, $holder)->update($values);
        } else {
            $id = (string) Str::uuid7();
            DB::table('access_grants')->insert([...$values, 'id' => $id, 'company_id' => $context->companyId(),
                'kind' => $kind, 'user_id' => $holder, 'created_at' => now()]);
        }
        $context->record(AccessGrantChanged::class, $id, ['access' => $kind, 'state' => $state]);

        return self::state($kind, $holder);
    }

    /**
     * Uživatel, za kterého aktér jedná (řemeslník sám, nebo parťák za něj). Přístup telefonu bez uživatele nemá komu patřit.
     *
     * @throws Rejection
     */
    public static function userOf(ActionContext $context): string
    {
        if (! $context->actor->actsForUser() || $context->actor->id === null) {
            throw new Rejection(self::USER_REQUIRED, 'O přístupu rozhoduje jen uživatel firmy.');
        }

        return $context->actor->id;
    }

    private static function row(string $kind, ?string $holder): Builder
    {
        $query = DB::table('access_grants')->where('company_id', CompanyContext::active())->where('kind', $kind);

        return $holder === null ? $query->whereNull('user_id') : $query->where('user_id', $holder);
    }
}
