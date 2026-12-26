<?php

namespace App\Domain\Company;

use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Location\GeoPoint;
use App\Models\User;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Členství uživatele ve firmě s rolí vlastník nebo člen (CONTEXT: Členství). Verzi (`version`)
 * posouvají jen `SetHomeBase` a `SetTradesmanAddress`; přijetí pozvání ji nemění.
 *
 * @property string $id
 * @property string $company_id
 * @property string $user_id
 * @property MembershipRole $role
 * @property MembershipState $state
 * @property int $version
 * @property string|null $home_base_address
 * @property string|null $home_base_place_id
 * @property float|null $home_base_latitude
 * @property float|null $home_base_longitude
 * @property string|null $salutation jak parťák oslovuje člena v rozhovoru s ním, jak to člen řekl (#1651)
 * @property TradesmanAddress $address_form oslovení člena, výchozí tykání (#1646)
 */
final class Membership extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = [];

    /**
     * Výchozí místo je jen pro firmu člena a zákazník ho nikdy nevidí (#819): z převodu členství
     * na pole nebo JSON vypadne, čte se jen přes `homeBase()`.
     *
     * @var list<string>
     */
    protected $hidden = ['home_base_address', 'home_base_place_id', 'home_base_latitude', 'home_base_longitude'];

    /** Aktivní členství daného uživatele ve firmě z kontextu. */
    public static function activeFor(string $userId): ?self
    {
        if (! Str::isUuid($userId)) {
            return null;
        }

        return self::query()->where('user_id', $userId)->where('state', MembershipState::Active->value)->first();
    }

    /**
     * Uživatel aktivního člena firmy z kontextu, kterému patří ověřené telefonní číslo, jinak `null`.
     * Telefony uživatelů jsou pod uživatelskou RLS a v kontextu firmy je nejde číst, proto se ptá
     * úzké funkce `SECURITY DEFINER` `find_member_id_by_phone` (#237), která vrací jen ID.
     *
     * @param  string  $phone  číslo v E.164
     */
    public static function userIdByPhone(string $phone): ?string
    {
        $userId = DB::scalar('select public.find_member_id_by_phone(?)', [$phone]);

        return is_string($userId) ? $userId : null;
    }

    /**
     * Uživatelé s aktivním členstvím ve firmě z kontextu.
     *
     * @return list<string>
     */
    public static function activeUserIds(): array
    {
        /** @var list<string> $userIds */
        $userIds = self::query()->where('state', MembershipState::Active->value)->pluck('user_id')->all();

        return $userIds;
    }

    /**
     * Jediný aktivní člen firmy v kontextu, jinak `null`. Co smí slyšet jen jeden člen, smí do výstupu pro všechny právě
     * tehdy, když je ve firmě sám.
     */
    public static function onlyActiveUserId(): ?string
    {
        $userIds = self::activeUserIds();

        return count($userIds) === 1 ? $userIds[0] : null;
    }

    /**
     * Uživatel aktivního vlastníka firmy `$companyId`; víc vlastníků: nejstarší členství, žádný: `null`. Za
     * něj parťák jedná, když práce žádného člena nemá (tah pro zákazníka, zpráva, kterou pošle sám). Čte ve
     * firmě z `CompanyContext::run()`.
     *
     * TODO(#596): až budou členové a přiřazení k zakázkám, parťák bude jednat za přiřazeného člověka.
     */
    public static function eldestOwner(string $companyId): ?string
    {
        return self::eldestOwnerMembership($companyId)?->user_id;
    }

    /** Členství nejstaršího aktivního vlastníka firmy `$companyId` ({@see self::eldestOwner()}), jedním dotazem. */
    public static function eldestOwnerMembership(string $companyId): ?self
    {
        return self::query()->where('company_id', $companyId)->where('role', MembershipRole::Owner->value)
            ->where('state', MembershipState::Active->value)->orderBy('created_at')->orderBy('id')->first();
    }

    /** Oslovení aktivního člena `$userId` z kontextu firmy, nebo `null`, když uživatel není zadaný nebo není aktivním členem (#1646). */
    public static function addressOf(?string $userId): ?TradesmanAddress
    {
        return $userId === null ? null : self::activeFor($userId)?->address_form;
    }

    /** Oslovení v rozhovoru, které si aktivní člen `$userId` řekl, nebo `null` (#1651); z kontextu firmy. */
    public static function salutationOf(?string $userId): ?string
    {
        return $userId === null ? null : self::activeFor($userId)?->salutation;
    }

    /** Výchozí místo člena, nebo `null`, když ho ještě neřekl. */
    public function homeBase(): ?HomeBase
    {
        if ($this->home_base_address === null) {
            return null;
        }
        $point = $this->home_base_latitude !== null && $this->home_base_longitude !== null
            ? new GeoPoint($this->home_base_latitude, $this->home_base_longitude)
            : null;

        return new HomeBase($this->home_base_address, $this->home_base_place_id, $point);
    }

    protected function casts(): array
    {
        return [
            'role' => MembershipRole::class,
            'state' => MembershipState::class,
            'address_form' => TradesmanAddress::class,
            'version' => 'integer',
            'home_base_latitude' => 'float',
            'home_base_longitude' => 'float',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
