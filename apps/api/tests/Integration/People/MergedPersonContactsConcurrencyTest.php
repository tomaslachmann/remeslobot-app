<?php

use App\Domain\People\Merge\UnmergedPerson;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Contacts\ContactQuestions;

/*
 * Šev 1 (#1113, D4, review #1372): odpověď na otázku u soukromého kontaktu během rozběhnutého sloučení se skutečnými
 * procesy. Sloučení přesouvá otázky pod zámkem kontaktů a odpověď člověka čte až pod ním.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | sloučení čeká na zámek kontaktů, odpověď přes ID sloučeného za ním | sloučení přesune otázku, odpověď `person_merged` s výsledným |
 */

uses(CleanDatabase::class);

beforeEach(fn () => config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]));

it('odpověď na otázku během rozběhnutého sloučení počká na zámek kontaktů a sloučeného odmítne', function () {
    $company = Companies::create('Hájek podlahy');
    $user = ContactQuestions::member($company);
    $from = ContactQuestions::customer($company, '+420777000222', [$user]);
    $into = ContactQuestions::customer($company, '+420777000111', []);
    ContactQuestions::offer($company, $user, $from);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        // Zámek kontaktů zastaví sloučení v kroku kontaktů (lidé už zamčení) a odpověď na začátku.
        $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key('contacts', $company->id)]);
        $processes['merge'] = AppProcess::start(<<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'merged_contacts_test'");
            $result = app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::tradesman($argv[1], '0190a000-0000-7000-8000-000000000001'),
                new App\Domain\People\Actions\MergePersons($argv[2], $argv[3]),
            );
            echo json_encode(['outcome' => $result->outcome->value]);
            PHP, [$company->id, $from, $into]);
        AppProcess::waitUntilBlocked('merged_contacts_test', 1, $processes);
        $processes['answer'] = AppProcess::start(<<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'merged_contacts_test'");
            $result = App\Support\Tenancy\UserContext::run($argv[2], fn () => app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]),
                new App\Domain\Contacts\Actions\ResolveContactConflict($argv[2], $argv[3], true),
            ));
            echo json_encode(['code' => $result->data['code'] ?? null, 'person_id' => $result->data['person_id'] ?? null]);
            PHP, [$company->id, $user, $from]);
        AppProcess::waitUntilBlocked('merged_contacts_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }

    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
    }

    expect(json_decode($processes['merge']->getOutput(), true))->toBe(['outcome' => 'ok'])
        ->and(json_decode($processes['answer']->getOutput(), true))->toBe(['code' => UnmergedPerson::MERGED, 'person_id' => $into])
        ->and(ContactQuestions::questions($company, $user))->toBe([['person_id' => $into, 'use_for_work' => null]]);
});
