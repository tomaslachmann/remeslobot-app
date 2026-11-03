<?php

use App\Domain\Company\MembershipRole;
use Tests\Support\CheckConstraints;

it('role členství v kódu a CHECK v databázi mají stejné hodnoty', function () {
    expect(CheckConstraints::values('memberships_role_check'))->toEqualCanonicalizing(array_column(MembershipRole::cases(), 'value'));
});
