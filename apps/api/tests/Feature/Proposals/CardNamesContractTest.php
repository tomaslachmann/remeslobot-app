<?php

use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Http\OpenApi\Names\Registries\ChainStepName;
use App\Http\OpenApi\Names\Registries\VatCodeName;
use Illuminate\Support\Facades\DB;
use Tests\Support\Contracts;

/*
 * Jména příkazů a kroků karet a kódy sazeb jsou v kontraktu výčty odvozené z registrů na serveru (#1979): mobil jimi
 * typuje své registry, takže překlep nebo přejmenování shodí kontrolu typů. Záměrně bez
 * `Proposals::registerTestModules()`: ty do registrů přidávají příkazy, které kontrakt neuvádí.
 */

/** @return array<string, mixed> */
function cardNameSchemas(): array
{
    return json_decode(Contracts::read('openapi.json'), true, flags: JSON_THROW_ON_ERROR)['components']['schemas'];
}

it('příkazy karty schválení mají v kontraktu výčet jmen z registru odložených příkazů a pole zůstává otevřené', function () {
    $schemas = cardNameSchemas();
    $names = $schemas['CommandName'];

    expect($names['type'])->toBe('string')
        ->and($names['enum'])->toBe(app(DeferredCommands::class)->names(), 'Kontrakt se rozešel s registrem příkazů, spusť pnpm contracts.')
        ->and($names['enum'])->toContain(ChainCommand::NAME, 'customer_reply', 'resend_message', 'issue_invoice', 'send_quote', 'resend_document')
        ->and($schemas['OpenApprovalProposal']['allOf'][1]['properties']['payload']['properties']['command']['properties']['type'])->toBe(['type' => 'string']);
});

it('kroky řetězu mají v kontraktu výčet příkazů z registru, které se ke kroku hlásí', function () {
    $steps = cardNameSchemas()['ChainStepName'];
    $chainable = array_values(array_filter(
        app(DeferredCommands::class)->names(),
        fn (string $name): bool => app(DeferredCommands::class)->get($name) instanceof ChainableCommand,
    ));

    expect($steps['type'])->toBe('string')
        ->and($steps['enum'])->toBe($chainable, 'Kontrakt se rozešel s registrem příkazů, spusť pnpm contracts.')
        ->and(ChainStepName::names())->toBe($chainable)
        ->and($steps['enum'])->toContain('hold_for_customer', 'cancel_for_tradesman', 'propose_appointment_time', 'offered_time_message', 'ended_time_message')
        ->and($steps['enum'])->not->toContain(ChainCommand::NAME);
});

it('kód sazby položky karty má v kontraktu výčet kódů z tabulky sazeb a null neplátce', function () {
    $vat = cardNameSchemas()['CardLinesRequest']['properties']['lines']['items']['properties']['vat_code'];
    $codes = DB::table('vat_rates')->distinct()->pluck('code')->all();
    sort($codes);

    expect($vat['type'])->toBe(['string', 'null'])
        ->and($vat['enum'])->toBe([...$codes, null], 'Kontrakt se rozešel s tabulkou vat_rates, spusť pnpm contracts.')
        ->and(VatCodeName::names())->toBe($codes)
        ->and($codes)->toContain('standard', 'reduced');
});
