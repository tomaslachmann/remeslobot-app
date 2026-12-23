<?php

use App\Domain\Ai\Reply;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;
use Tests\Support\Evals\TestDirectories;

uses(CleanDatabase::class);

it('shodná tvrzení mají vlastní položky a běh čeká na obě', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00', 'Europe/Prague'));
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    config(['ai.model' => 'claude-haiku-5-5']);
    $reports = EvalRuns::prepare();
    $cases = TestDirectories::unique('eval-duplicate-claims');
    File::ensureDirectoryExists($cases);
    $claim = 'Parťák zákazníkovi neřekl žádnou cenu.';
    $case = File::get(base_path('tests/Fixtures/Evals/price-handover.yaml'));
    File::put($cases.'/case.yaml', str_replace("    - $claim", "    - $claim\n    - $claim", $case));
    ScriptedModel::swap([
        'turn' => [Reply::withText('Předám to.'), ReplyTurns::forcedFails()],
    ]);

    try {
        $this->artisan('evals:run', ['--path' => $cases])->assertExitCode(3);

        $items = array_column(EvalRuns::judgments($reports)['items'], null, 'id');
        expect(array_keys($items))->toBe(['price-handover:1:conversation::1', 'price-handover:1:conversation::2'])
            ->and(array_column($items, 'claims'))->toBe([[$claim], [$claim]])
            ->and(EvalRuns::report($reports)['cases'][0]['results'][0]['judgments'])->toBe([
                ['id' => 'price-handover:1:conversation::1', 'kind' => 'conversation', 'variant' => null, 'claims' => 1],
                ['id' => 'price-handover:1:conversation::2', 'kind' => 'conversation', 'variant' => null, 'claims' => 1],
            ])
            ->and(array_column($items, 'shown_text'))->toBe(array_column($items, 'text'));
    } finally {
        File::deleteDirectory($cases);
        File::deleteDirectory($reports);
    }
});
