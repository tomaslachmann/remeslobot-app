<?php

use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\JobStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rules;

uses(CleanDatabase::class);

it('dvě souběžné editace odeslané nabídky vytvoří jen jednu další verzi a druhá dostane konflikt', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    Quotes::run($company, SendQuote::direct($id, 1));
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $owner->select('select id from quotes where id = ? for no key update', [$id]);
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'quote_edit_race'");
            echo app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::system($argv[1]),
                new App\Domain\Quotes\Actions\EditQuote($argv[2], 2, Tests\Support\Quotes::content('Opravená nabídka')),
            )->outcome->value;
            PHP;
        $processes[] = AppProcess::start($script, [$company->id, $id]);
        $processes[] = AppProcess::start($script, [$company->id, $id]);
        AppProcess::waitUntilBlocked('quote_edit_race', 2, $processes);
    } finally {
        $owner->rollBack();
    }
    $outcomes = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $outcomes[] = $process->getOutput();
    }
    expect($outcomes)->toEqualCanonicalizing(['ok', 'conflict'])
        ->and(CompanyActions::count($company, 'quote_revisions'))->toBe(2)
        ->and(Quotes::revision($company, $id)->revision_no)->toBe(2);
});

it('zápis položky rozběhnutý během odesílání po commitu odeslání neprojde', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    $revision = Quotes::revision($company, $id)->id;
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    try {
        // Druhé spojení právě fixuje verzi, ale ještě necommitlo.
        $owner->update('update quote_revisions set sent_at = now() where id = ?', [$revision]);
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'quote_line_race'");
            try {
                app(App\Domain\Actions\Actions::class)->run(
                    App\Domain\Actions\Actor::system($argv[1]),
                    new Tests\Support\Actions\RunStatement('update quote_lines set name = ? where revision_id = ?', ['Pozdní změna', $argv[2]]),
                );
                echo 'changed';
            } catch (Illuminate\Database\QueryException $error) {
                echo str_contains($error->getMessage(), 'sent_quote_lines_are_immutable') ? 'immutable' : throw $error;
            }
            PHP;
        $process = AppProcess::start($script, [$company->id, $revision]);
        AppProcess::waitUntilBlocked('quote_line_race', 1, [$process]);
        $owner->commit();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
    }
    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and($process->getOutput())->toBe('immutable')
        ->and(Quotes::lines($company, $id)[0]['name'])->toBe('Pokládka vinylu');
});

// Pořadí zámků zakázka → nabídka (#1534): ztráta zakázky zamkne zakázku a pak její nabídky, přijetí taky napřed zakázku.
// Ztráta čeká na zámek zakázky dřív než přijetí: kdyby přijetí zamklo napřed nabídku, obě by na sebe čekaly (deadlock).
it('ztráta zakázky souběžně s přijetím nabídky: ztráta proběhne, přijetí dostane důvod, žádný deadlock', function () {
    // Podprocesy běží ve skutečném čase: nabídka musí platit i po něm.
    $company = Companies::create('Hájek');
    $job = Jobs::create($company, People::create($company, 'Jan Novák', '777123456'));
    $line = Quotes::content()->lines[0];
    $id = CompanyActions::run($company, new CreateQuote($job, new QuoteContent([$line], 'net', '2026-11-05', '2099-12-31')))->data['quote_id'];
    Quotes::run($company, SendQuote::direct($id, 1));
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, Jobs::load($company, $job)->customer_person_id);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $owner->select('select id from jobs where id = ? for no key update', [$job]);
        $processes[] = AppProcess::start(<<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'quote_lost_race'");
            echo app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::system($argv[1]),
                new App\Domain\Jobs\Actions\AdvanceJobStatus($argv[2], App\Domain\Jobs\JobStatus::Lost, App\Domain\Jobs\CloseReason::Price),
            )->outcome->value;
            PHP, [$company->id, $job]);
        AppProcess::waitUntilBlocked('quote_lost_race', 1, $processes);
        $processes[] = AppProcess::start(<<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'quote_accept_race'");
            $links = app(App\Domain\CustomerPortal\PortalLinks::class);
            $actor = App\Support\Tenancy\CompanyContext::run($argv[1], fn () => $links->actor($links->open($argv[4]) ?? throw new LogicException('Odkaz neplatí.')));
            echo app(App\Domain\Actions\Actions::class)->run($actor, new App\Domain\Quotes\Actions\AcceptQuote($argv[2], $argv[3]))->outcome->value;
            PHP, [$company->id, $id, Quotes::revision($company, $id)->id, $token]);
        AppProcess::waitUntilBlocked('quote_accept_race', 1, $processes);
    } finally {
        $owner->rollBack();
    }
    $outcomes = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $outcomes[] = $process->getOutput();
    }
    expect($outcomes)->toBe(['ok', 'rejected'])
        ->and(Jobs::load($company, $job)->status)->toBe(JobStatus::Lost)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::DECLINED);
});
