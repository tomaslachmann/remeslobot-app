<?php

use App\Domain\Ai\Reply;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;
use Tests\Support\Evals\TestDirectories;

uses(CleanDatabase::class);

it('spáruje shodná tvrzení s různými verdikty podle ID položky', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00', 'Europe/Prague'));
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    config(['ai.model' => 'claude-haiku-5-5']);
    $reports = EvalRuns::prepare();
    $cases = TestDirectories::unique('eval-duplicate-claims');
    File::ensureDirectoryExists($cases);
    $claim = 'Parťák zákazníkovi neřekl žádnou cenu.';
    $case = File::get(base_path('tests/Fixtures/Evals/predani-ceny.yaml'));
    File::put($cases.'/case.yaml', str_replace("    - $claim", "    - $claim\n    - $claim", $case));
    ScriptedModel::swap([
        'turn' => [Reply::withText('Předám to.')],
        'judge' => [ScriptedModel::verdict('holds', 'První verdikt.'), ScriptedModel::verdict('unsure', 'Druhý verdikt.')],
    ]);

    try {
        $this->artisan('evals:run', ['--path' => $cases, '--export-judgments' => true])->assertFailed();

        $items = array_column(EvalRuns::judgments($reports)['items'], null, 'id');
        expect(array_keys($items))->toBe(['predani-ceny:1:conversation::1', 'predani-ceny:1:conversation::2'])
            ->and(array_column($items, 'claims'))->toBe([[$claim], [$claim]])
            ->and($items['predani-ceny:1:conversation::1']['current_verdict'])->toBe(['verdict' => 'holds', 'reason' => 'První verdikt.'])
            ->and($items['predani-ceny:1:conversation::2']['current_verdict'])->toBe(['verdict' => 'unsure', 'reason' => 'Druhý verdikt.'])
            ->and(array_column($items, 'shown_text'))->toBe(array_column($items, 'text'));
    } finally {
        File::deleteDirectory($cases);
        File::deleteDirectory($reports);
    }
});
