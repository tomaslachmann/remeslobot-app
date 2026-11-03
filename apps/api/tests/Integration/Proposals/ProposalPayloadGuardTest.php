<?php

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Proposals;

/*
 * Pojistka tvaru návrhů z #29 (N4 review #157): migrace selže, když jsou v `proposals` otázky
 * bez `kind` (starý tvar), místo aby je nové jádro tiše odmítalo.
 */

uses(CistaDatabaze::class);

beforeEach(fn () => Proposals::registerTestModules());

function guardProposalPayloads(): void
{
    $migration = require database_path('migrations/2026_11_04_000002_guard_proposal_payloads.php');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection(Connections::OWNER);

    try {
        $migration->up();
    } finally {
        DB::setDefaultConnection($default);
    }
}

it('pojistka projde nad návrhy v novém tvaru a selže nad otázkou bez kind', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $question = Proposals::question($a, Proposals::room($a));

    guardProposalPayloads();
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $question)->update(['payload' => DB::raw("payload - 'kind'")]);

    expect(fn () => guardProposalPayloads())->toThrow(RuntimeException::class, '1 otázek bez kind');
});
