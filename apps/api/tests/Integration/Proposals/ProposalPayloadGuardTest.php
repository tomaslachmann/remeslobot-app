<?php

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Proposals;

/*
 * Pojistka tvaru návrhů z #29 (N4 review #157): migrace selže, když jsou v `proposals` otázky
 * bez `kind` (starý tvar), místo aby je nové jádro tiše odmítalo.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Proposals::registerTestModules());

function guardProposalPayloads(): void
{
    OwnerMigration::up('2026_11_04_000002_guard_proposal_payloads');
}

it('pojistka projde nad návrhy v novém tvaru a selže nad otázkou bez kind', function () {
    $a = Companies::create('Hájek instalatérství');
    $question = Proposals::question($a, Proposals::room($a));

    guardProposalPayloads();
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $question)->update(['payload' => DB::raw("payload - 'kind'")]);

    expect(fn () => guardProposalPayloads())->toThrow(RuntimeException::class, '1 otázek bez kind');
});
