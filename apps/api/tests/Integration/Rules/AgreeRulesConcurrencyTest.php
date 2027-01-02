<?php

use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rules;

uses(CleanDatabase::class);

it('řemeslník v Šuplíku zruší „chystej“ ve chvíli, kdy potvrzuje kartu, která s ním počítá: karta počká, pozná to a nezapíše nic (#2538)', function () {
    $company = Companies::create('Hájek podlahy');
    $prepares = Rules::activity($company, true);
    $basis = CompanyContext::run($company->id, fn (): string => AgreementPreview::of([
        new AgreeRule('activity', 'company', null, 'Věta.', 'sentence', ['activity' => 'accountant_pack', 'enabled' => true]),
        new AgreeRule('autonomy', 'company', null, 'Věta.', 'sentence', ['level' => 'act', 'area' => 'accountant_pack']),
    ])->basis());
    $count = Rules::count($company);
    $actor = Rules::tradesman($company);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $process = null;

    try {
        // Rozdělané zrušení: drží sdílený zámek dohod firmy a dohodu už ukončilo, jen ještě nepotvrdilo transakci.
        $owner->select('select pg_advisory_xact_lock_shared(hashtextextended(?, 0))', [TransactionLock::key('rules', $company->id)]);
        $owner->update('update rule_versions set valid_during = tstzrange(lower(valid_during), now()) where id = ?', [$prepares]);
        $process = AppProcess::start(<<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'agree_rules_test'");
            $part = fn (string $kind, array $params) => new App\Domain\Rules\Actions\AgreeRule($kind, 'company', null, 'Věta.', 'sentence', $params);
            $agree = new App\Domain\Rules\Actions\AgreeRules([$part('activity', ['activity' => 'accountant_pack', 'enabled' => true]), $part('autonomy', ['level' => 'act', 'area' => 'accountant_pack'])], null, [], $argv[3]);
            $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), $agree);
            echo json_encode([$result->outcome->value, $result->data['code'] ?? null]);
            PHP, [$company->id, (string) $actor->id, $basis]);
        AppProcess::waitUntilBlocked('agree_rules_test', 1, [$process]);
        $owner->commit();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
    }
    $process->wait();

    expect(json_decode($process->getOutput(), true))->toBe(['rejected', 'rule_crossing_changed'], AppProcess::output($process))
        ->and(Rules::count($company))->toBe($count);
});
