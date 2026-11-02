<?php

use App\Domain\Company\MembershipRole;
use Illuminate\Support\Facades\DB;

it('role členství v kódu a CHECK v databázi mají stejné hodnoty', function () {
    $check = (string) DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'memberships_role_check'");
    preg_match_all("/'([^']+)'/", $check, $values);

    expect($values[1])->toEqualCanonicalizing(array_column(MembershipRole::cases(), 'value'));
});
