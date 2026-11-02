<?php

namespace App\Domain\Company;

use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Aktivní členství přihlášeného uživatele napříč firmami, čtená přes politiku na vlastní
 * členství (`membership_user_select`, #100) v `UserContext::run`, bez kontextu firmy.
 * Teprve ověřené aktivní členství smí otevřít kontext firmy.
 */
final class OwnMemberships
{
    /**
     * @return list<array{company_id: string, role: MembershipRole}>
     */
    public static function active(): array
    {
        $rows = DB::table('memberships')
            ->where('user_id', UserContext::active())
            ->where('state', MembershipState::Active->value)
            ->orderBy('created_at')
            ->get(['company_id', 'role']);
        $memberships = [];
        foreach ($rows as $row) {
            if (is_string($row->company_id) && is_string($row->role)) {
                $memberships[] = ['company_id' => $row->company_id, 'role' => MembershipRole::from($row->role)];
            }
        }

        return $memberships;
    }

    /** Role uživatele ve firmě, nebo null, když v ní nemá aktivní členství. */
    public static function roleIn(string $companyId): ?MembershipRole
    {
        if (! Str::isUuid($companyId)) {
            return null;
        }
        $role = DB::table('memberships')
            ->where('user_id', UserContext::active())
            ->where('company_id', $companyId)
            ->where('state', MembershipState::Active->value)
            ->value('role');

        return is_string($role) ? MembershipRole::from($role) : null;
    }
}
