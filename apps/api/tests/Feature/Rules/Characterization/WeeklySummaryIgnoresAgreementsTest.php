<?php

use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Memories;
use Tests\Support\Rules;
use Tests\Support\Scheduling\ActivityRuns;

/*
 * Charakterizace dnešního chování (#2536, epik #2533; scénáře 31 a 32 přílohy ADR 0051): týdenní shrnutí „Tento týden
 * jsem se naučila“ skládá kód a dohod se neptá. Samotné shrnutí drží `LearnedWeekTest`.
 *
 * | Situace | Dnes | Cíl | Etapa |
 * |---|---|---|---|
 * | „Týdenní shrnutí nechci.“ (volná dohoda) | shrnutí se do rozhovoru připíše | činnost vypnutá: příkaz nic nezapíše (scénář 31) | 5 (#2540) |
 * | „ničím mě neruš“ (`notify` `quiet`; před etapou 2 nejblíž „ve všem jednej sama“, `alone`) | shrnutí se do rozhovoru připíše | `notify` `quiet`/`log`: do rozhovoru se nepřipíše (scénář 32) | 4 (#2539) |
 */

beforeEach(function () {
    $this->travelTo('2026-11-09 08:00:00');
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
});

// DNES, změní etapy 4 (#2539) a 5 (#2540): týdenní shrnutí nejde dohodou vypnout ani ztišit.
it('týdenní shrnutí se do rozhovoru připíše, i když ho řemeslník nechce nebo nechce být rušen', function (string $kind, string $sentence, array $params) {
    // Později než výchozí dohody: verze, která v tutéž chvíli vznikla i skončila, neprojde.
    $this->travel(1)->minutes();
    Rules::id(Rules::agree($this->firm, $kind, 'company', null, $sentence, $params));
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.', kind: 'preference');

    $this->travelTo('2026-11-13 17:30:00');
    ActivityRuns::plan($this->firm);
    $this->artisan('activities:run-due')->assertSuccessful();
    $entries = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/day")->assertOk()->json('entries');
    $blocks = array_values(array_filter(array_column($entries, 'block'), fn (?array $block) => ($block['type'] ?? null) === 'learned_week'));

    expect(array_map(fn (array $block): array => array_column($block['slots']['memories'], 'text'), $blocks))->toBe([['Lepidlo bereme u Nováka.']]);
})->with([
    'volná dohoda' => ['free', 'Týdenní shrnutí nechci.', []],
    '„ničím mě neruš“ (`notify` `quiet`)' => ['notify', Rules::COMPOSED, ['mode' => 'quiet']],
])->group('agreements-today');
