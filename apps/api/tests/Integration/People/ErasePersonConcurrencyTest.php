<?php

use App\Domain\Actions\Actor;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Document;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\CustomerAnswer\CustomerAnswer;
use App\Support\Tenancy\Connections;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Contacts\ContactQuestions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\DraftRevisions;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Souběh výmazu člověka (#296, díly A až B4), skutečné transakce.
 *
 * | Souběh | Výsledek |
 * |---|---|
 * | dva výmazy téhož člověka | jeden vymaže, druhý bez chyby skončí `erased: false` |
 * | zápis k člověku během výmazu | počká a skončí `person_erased`, nic nevrátí |
 * | vložení s cizím klíčem na člověka drží jeho řádek | výmaz počká |
 * | paměť k zakázce nebo dohoda během výmazu | počká a skončí `person_erased` |
 * | adresa, název nebo dohoda zakázky během výmazu zákazníka | počká a skončí `person_erased` |
 * | adresa, dohoda nebo paměť zakázky, která mezitím přešla na vymazaného | konflikt, nic se nezapíše |
 * | nový termín zakázky během výmazu zákazníka | počká a skončí `job_closed` |
 * | oprava popisu nákladu u zakázky během výmazu zákazníka | počká bez zámku nákladu (žádný deadlock) a skončí `person_erased`, popis se nevrátí ani nezůstane ve vstupu příkazu |
 * | odmítnutí nabídky, které neprojde a zákazníka samo nezamyká, během výmazu | počká a důvod se do vstupu příkazu neuloží |
 * | úprava dokumentu během výmazu zákazníka | počká a skončí `person_erased`, název se do vstupu příkazu neuloží |
 * | nový koncept faktury a úprava konceptu (u zakázky i přímo na člověka) během výmazu zákazníka | počkají a skončí `person_erased`, položky se do vstupu příkazu neuloží |
 * | vystavení odmítnuté kvůli odhadnuté sazbě během výmazu zákazníka | počká a důvod s názvem položky se neuloží |
 * | vystavení drží koncept, na který výmaz čeká | výmaz počká, vystavený doklad zůstane |
 * | záznam Zápisníku o člověku během výmazu | počká a skončí `person_erased`, text se do vstupu příkazu neuloží |
 * | výmaz, zatímco se k záznamu o člověku doplňuje další | počká a smaže záznam i s oběma vazbami |
 * | přesun termínu, který vznikne, zatímco výmaz čeká na původní termín | výmaz ho uvidí a uvolní |
 * | nabídka otázky ke kontaktu, zatímco výmaz drží člověka | nečeká (deadlock), otázku nenabídne |
 * | ukončení dohody člověka během výmazu | výmaz počká na jeho zámek a dohodu smaže |
 * | zapomenutí paměti nebo ukončení dohody drží řádek a sahá na návrh člověka | výmaz na ně čeká bez zámku návrhu (žádný deadlock) |
 */

uses(CleanDatabase::class);

/** Akce `$argv[2]` nad člověkem `$argv[3]` za řemeslníka `$argv[5]`. */
const ERASURE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'person_erasure_test'");
    app()->bind(App\Domain\Actions\SignatureVerifier::class, Tests\Support\Proposals\AcceptSignatures::class);
    $id = $argv[3];
    $action = match ($argv[2]) {
        'erase' => new App\Domain\People\Actions\ErasePerson($id),
        'refusal' => new App\Domain\People\Actions\SetContactRefusal($id, true),
        'remember' => new App\Domain\Memories\Actions\RememberMemory('person', $id, 'fact', 'Má rád kávu.', 'said'),
        'job' => new App\Domain\Jobs\Actions\CreateJob($id, 'Koupelna'),
        'agree' => new App\Domain\Rules\Actions\AgreeRule('tone', 'person', $id, 'Paní Horákové vykej.', 'sentence'),
        'job_agree' => new App\Domain\Rules\Actions\AgreeRule('free', 'job', $argv[4], 'Paní Horákové vykej.', 'sentence'),
        'job_site' => new App\Domain\Jobs\Actions\SetJobSite($argv[4], 'Lipová 12, Kolín'),
        'job_title' => new App\Domain\Jobs\Actions\RenameJob($argv[4], 'Koupelna Horáková', 1),
        'job_hold' => new App\Domain\Appointments\Actions\HoldAppointment($argv[4], '0190a000-0000-7000-8000-000000000001', App\Domain\Calendar\AppointmentKind::Survey, [new App\Support\Time\TimeRange(new DateTimeImmutable('2027-03-01 09:00'), new DateTimeImmutable('2027-03-01 10:00'))]),
        'job_visit' => new App\Domain\Appointments\Actions\RecordAgreedAppointment($argv[4], App\Domain\Calendar\AppointmentKind::Survey, [new App\Support\Time\TimeRange(new DateTimeImmutable('2027-03-01 09:00'), new DateTimeImmutable('2027-03-01 10:00'))]),
        'cost_text' => new App\Domain\Costs\Actions\CorrectCost($argv[4], 1, description: 'cesta k Horákové, druhá'),
        'quote_decline' => new App\Domain\Quotes\Actions\DeclineQuote($argv[4], '0190a000-0000-7000-8000-000000000002', 'Horáková na to nemá.'),
        'paper_edit' => new App\Domain\Papers\Actions\EditPaper($argv[4], 1, title: 'Záruka Horáková'),
        'invoice_draft' => new App\Domain\Documents\Actions\CreateDocumentDraft($argv[4], 'invoice'),
        'invoice_issue' => App\Domain\Documents\Actions\IssueDocument::direct($argv[4], 2, 1, 'x', App\Domain\Documents\Totals\PaymentMethod::Cash),
        'invoice_lines' => new App\Domain\Documents\Actions\ReviseInvoiceDraft($argv[4], 2, [new App\Domain\Documents\Drafts\DraftLine('Dlažba Horáková', '1', App\Domain\Units\Unit::Piece, 10000, null, 'said', null, false)]),
        'note' => new App\Domain\Notebook\Actions\AddNotebookEntry('Nápady', 'Horáková chce plot', null, null, null, 'conversation', personIds: [$id]),
        'job_memory' => new App\Domain\Memories\Actions\RememberMemory('job', $argv[4], 'fact', 'Klíče pod rohožkou.', 'said'),
    };
    $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[5]), $action, null, Tests\Support\Documents\Issuing::SIGNED);
    echo json_encode(['outcome' => $result->outcome->value, 'code' => $result->data['code'] ?? null, 'erased' => $result->data['erased'] ?? null]);
    PHP;

/**
 * Spustí akce, dokud `$hold` drží řádek člověka z jiné transakce, ověří, že na něj čekají, a po commitu vrátí jejich výsledky.
 *
 * @param  list<string>  $actions
 * @param  Closure|null  $whileWaiting  co držitel udělá, až na něj akce čekají
 * @param  string  $userId  řemeslník, za kterého akce běží (vlastník firmy tam, kde ho akce vyžaduje)
 * @return list<array{outcome: string, code: string|null, erased: bool|null}>
 */
function erasureRace(string $companyId, string $personId, array $actions, Closure $hold, string $jobId = '', ?Closure $whileWaiting = null, string $userId = '0190a000-0000-7000-8000-000000000001'): array
{
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $hold($owner);
        foreach ($actions as $action) {
            $processes[] = AppProcess::start(ERASURE_SCRIPT, [$companyId, $action, $personId, $jobId, $userId]);
        }
        // 30 s místo výchozích 10: každý proces zavádí celou aplikaci a pod zátěží startuje pomalu. Není to
        // uváznutí (to by Postgres po `deadlock_timeout` shodil chybou), delší lhůta ho neschová.
        AppProcess::waitUntilBlocked('person_erasure_test', count($actions), $processes, seconds: 30);
        if ($whileWaiting !== null) {
            $whileWaiting($owner);
        }
        $owner->commit();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
    }

    return array_map(function ($process): array {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));

        return json_decode($process->getOutput(), true);
    }, $processes);
}

/** @return array<string, mixed> vstup jediného příkazu typu `$type`, jak zůstal v záznamu */
function storedInput(string $type): array
{
    return json_decode(DB::connection(Connections::OWNER)->table('action_invocations')->where('command_type', $type)->sole()->input, true);
}

it('dva souběžné výmazy téhož člověka skončí bez chyby, vymaže jen jeden', function () {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');

    $results = erasureRace($company->id, $id, ['erase', 'erase'], fn ($owner) => $owner->select('select id from persons where id = ? for update', [$id]));

    expect(array_column($results, 'outcome'))->toBe(['ok', 'ok'])
        ->and(array_column($results, 'erased'))->toEqualCanonicalizing([true, false])
        ->and(DB::connection(Connections::OWNER)->table('domain_events')->where('type', 'person.erased')->count())->toBe(1);
});

it('zápis k člověku souběžný s výmazem počká a odmítne se, k vymazanému nic nepřibude', function () {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');

    // Rozběhnutý výmaz: drží zámek jako `ErasePerson` a jeho zápis ještě nikdo nevidí.
    $results = erasureRace($company->id, $id, ['refusal', 'remember', 'job'], function ($owner) use ($id): void {
        $owner->select('select id from persons where id = ? for update', [$id]);
        $owner->table('person_identifiers')->where('person_id', $id)->delete();
        $owner->table('persons')->where('id', $id)->update(['display_name' => null, 'erased_at' => now()]);
    });

    $owner = DB::connection(Connections::OWNER);
    expect(array_column($results, 'code'))->toBe(['person_erased', 'person_erased', 'person_erased'])
        ->and($owner->table('memories')->count())->toBe(0)
        ->and($owner->table('jobs')->count())->toBe(0)
        ->and($owner->table('persons')->where('id', $id)->value('contact_refused'))->toBeFalse();
});

it('výmaz počká i na vložení, které na člověka odkazuje jen cizím klíčem', function () {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');

    // Zámek, který bere vložení řádku s cizím klíčem na člověka; se zámkem pro úpravu nekoliduje.
    $results = erasureRace($company->id, $id, ['erase'], fn ($owner) => $owner->select('select id from persons where id = ? for key share', [$id]));

    expect($results)->toBe([['outcome' => 'ok', 'code' => null, 'erased' => true]]);
});

it('paměť k zakázce a dohoda souběžné s výmazem zákazníka počkají a odmítnou se', function () {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($company, $id);

    $results = erasureRace($company->id, $id, ['job_memory', 'agree'], function ($owner) use ($id): void {
        $owner->select('select id from persons where id = ? for update', [$id]);
        $owner->table('person_identifiers')->where('person_id', $id)->delete();
        $owner->table('persons')->where('id', $id)->update(['display_name' => null, 'erased_at' => now()]);
    }, $job);

    $owner = DB::connection(Connections::OWNER);
    expect(array_column($results, 'code'))->toBe(['person_erased', 'person_erased'])
        ->and($owner->table('memories')->count())->toBe(0)
        ->and($owner->table('rule_versions')->where('scope_id', $id)->count())->toBe(0);
});

it('nabídka otázky ke kontaktu na mazaného člověka nečeká, takže se s výmazem nezablokuje', function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    [$company] = Companies::two();
    $user = ContactQuestions::member($company);
    $id = ContactQuestions::customer($company, '+420777000111', [$user]);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    try {
        // Rozběhnutý výmaz drží člověka a na zámek kontaktů teprve čeká; čekající nabídka by tu skončila na `lock_timeout`.
        $owner->select('select id from persons where id = ? for update', [$id]);
        DB::statement("set lock_timeout = '2s'");
        $asked = ContactQuestions::offer($company, $user, $id)->data['asked'];
    } finally {
        $owner->rollBack();
        DB::statement('set lock_timeout = default');
    }

    expect($asked)->toBeFalse()
        ->and(ContactQuestions::questions($company, $user))->toBe([])
        ->and(ContactQuestions::offer($company, $user, $id)->data['asked'])->toBeTrue();
});

it('výmaz počká na rozběhnuté ukončení dohody a dohodu smaže, konec zapíše jen to ukončení', function () {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');
    $version = Rules::version($company, Rules::id(Rules::agree($company, 'tone', 'person', $id, 'Paní Horákové vykej.')));

    // `EndRule` zamkne dohodu a verzi mění až potom. Výmaz proto nesmí držet verzi, dokud čeká na dohodu: to by byl
    // deadlock. `lock_timeout` z něj udělá jistou chybu, místo aby databáze vybrala oběť a výmaz se tiše zopakoval.
    $holdRule = fn ($owner) => $owner->select('select id from rules where id = ? for no key update', [$version->rule_id]);
    $results = erasureRace($company->id, $id, ['erase'], $holdRule, whileWaiting: function ($owner) use ($version): void {
        $owner->statement("set local lock_timeout = '500ms'");
        $owner->update("update rule_versions set valid_during = tstzrange(lower(valid_during), lower(valid_during) + interval '1 second', '[)') where id = ?", [$version->id]);
        $owner->table('rules')->where('id', $version->rule_id)->update(['state' => 'ended']);
    });

    $owner = DB::connection(Connections::OWNER);
    expect($results)->toBe([['outcome' => 'ok', 'code' => null, 'erased' => true]])
        ->and($owner->table('rules')->where('id', $version->rule_id)->count())->toBe(0)
        ->and($owner->table('domain_events')->where('type', 'rule.ended')->count())->toBe(0);
});

it('výmaz nedrží návrhy člověka, dokud čeká na jeho paměť nebo dohodu: kdo je drží, na návrh dosáhne', function (string $table) {
    [$company] = Companies::two();
    $room = Proposals::room($company, '+420777000111');
    $id = (string) Rooms::room($company, $room)->person_id;
    $card = Proposals::question($company, $room);
    $held = [
        'memories' => fn (): string => Memories::id(Memories::remember($company, 'Má ráda kávu.', 'person', $id)),
        'rules' => fn (): string => Rules::version($company, Rules::id(Rules::agree($company, 'tone', 'person', $id, 'Paní Horákové vykej.')))->rule_id,
    ][$table]();

    // Zapomenutí poznámky drží paměť a pak sahá na návrh, ze kterého vznikla; schválené ukončení dohody drží dohodu
    // a pak se vyřizuje jeho návrh. Výmaz proto bere paměti a dohody před návrhy: obráceně by to byl deadlock, tady
    // z něj `lock_timeout` dělá jistou chybu.
    $results = erasureRace($company->id, $id, ['erase'], fn ($owner) => $owner->select("select id from {$table} where id = ? for update", [$held]), whileWaiting: function ($owner) use ($card): void {
        $owner->statement("set local lock_timeout = '500ms'");
        $owner->select('select id from proposals where id = ? for update', [$card]);
    });

    expect($results)->toBe([['outcome' => 'ok', 'code' => null, 'erased' => true]])
        ->and(Proposals::load($company, $card)->erased_at)->not->toBeNull();
})->with(['memories', 'rules']);

it('adresa, název a dohoda zakázky souběžné s výmazem zákazníka počkají a odmítnou se', function () {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($company, $id, 'Koupelna');

    $results = erasureRace($company->id, $id, ['job_site', 'job_title', 'job_agree'], function ($owner) use ($id): void {
        $owner->select('select id from persons where id = ? for update', [$id]);
        $owner->table('person_identifiers')->where('person_id', $id)->delete();
        $owner->table('persons')->where('id', $id)->update(['display_name' => null, 'erased_at' => now()]);
    }, $job);

    expect(array_column($results, 'code'))->toBe(['person_erased', 'person_erased', 'person_erased'])
        ->and(Jobs::load($company, $job)->only(['title', 'job_site_address', 'version']))->toBe(['title' => 'Koupelna', 'job_site_address' => null, 'version' => 1]);
});

it('adresa, dohoda ani paměť zakázky, která mezitím přešla na vymazaného zákazníka, se nezapíše', function () {
    [$company] = Companies::two();
    $job = Jobs::create($company, $id = People::create($company, 'Petr Malý', '+420777000222'), 'Koupelna');
    $erased = People::create($company, 'Jana Horáková', '+420777000111');

    // Zápis už přečetl a zamkl původního zákazníka a čeká na zakázku, kterou převádí `ChangeJobCustomer`.
    $results = erasureRace($company->id, $id, ['job_site', 'job_agree', 'job_memory'], function ($owner) use ($job, $erased): void {
        $owner->table('persons')->where('id', $erased)->update(['display_name' => null, 'erased_at' => now()]);
        $owner->table('jobs')->where('id', $job)->update(['customer_person_id' => $erased]);
    }, $job);

    $owner = DB::connection(Connections::OWNER);
    expect(array_column($results, 'outcome'))->toBe(['conflict', 'conflict', 'conflict'])
        ->and(Jobs::load($company, $job)->job_site_address)->toBeNull()
        ->and($owner->table('rule_versions')->count())->toBe(0)
        ->and($owner->table('memories')->count())->toBe(0);
});

it('nový termín zakázky souběžný s výmazem zákazníka počká a nevznikne', function () {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($company, $id);

    $results = erasureRace($company->id, $id, ['job_hold', 'job_visit'], function ($owner) use ($id, $job): void {
        $owner->select('select id from persons where id = ? for update', [$id]);
        $owner->table('jobs')->where('id', $job)->update(['status' => 'lost', 'close_reason' => 'other']);
    }, $job);

    expect(array_column($results, 'code'))->toBe(['job_closed', 'job_closed'])
        ->and(DB::connection(Connections::OWNER)->table('appointments')->count())->toBe(0);
});

it('přesun, který vznikl, zatímco výmaz čekal na původní termín, výmaz také uvolní', function () {
    $scene = Appointments::scene();
    $start = CarbonImmutable::now(Appointments::TIMEZONE)->addWeeks(2)->startOfWeek()->setTime(9, 0);
    $original = $scene->agreed(new TimeRange($start, $start->addHour()));
    $reschedule = (string) Str::uuid7();

    $results = erasureRace($scene->company->id, $scene->customerId, ['erase'],
        fn ($owner) => $owner->select('select id from appointments where id = ? for no key update', [$original]),
        whileWaiting: fn ($owner) => $owner->insert(<<<'SQL'
            insert into appointments select (jsonb_populate_record(a, jsonb_build_object(
                'id', ?::text, 'state', 'awaiting_customer', 'replaces_appointment_id', a.id, 'hold_expires_at', now() + interval '1 day', 'timer', null, 'timer_at', null
            ))).* from appointments a where a.id = ?
            SQL, [$reschedule, $original]));

    expect(array_column($results, 'outcome'))->toBe(['ok'])
        ->and($scene->load($original)->state)->toBe(AppointmentState::Cancelled)
        ->and($scene->load($reschedule)->state)->toBe(AppointmentState::Released);
});

it('oprava popisu nákladu souběžná s výmazem zákazníka počká před zámkem nákladu a popis nevrátí', function () {
    [$company] = Companies::two();
    Companies::addMember($company, $owner = Companies::user());
    $id = People::create($company, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($company, $id, 'Koupelna');
    $cost = CompanyActions::string(CompanyActions::run($company, new RecordCost(CostOrigin::Spoken, null, $job, null, null, 50000, 'CZK', null, [], description: 'cesta k Horákové'), actor: Actor::tradesman($company->id, (string) $owner->id))->data['cost_id'] ?? null, 'náklad nevznikl');

    // Výmaz drží člověka a až pak sahá na náklad (`CostsErasureStep`). Oprava, která by náklad zamkla dřív než
    // zákazníka, by tu s výmazem uvázla a Postgres by jednu stranu shodil.
    $results = erasureRace($company->id, $id, ['cost_text'], function ($owner) use ($id): void {
        $owner->select('select id from persons where id = ? for update', [$id]);
        $owner->table('persons')->where('id', $id)->update(['display_name' => null, 'erased_at' => now()]);
    }, $cost, fn ($owner) => $owner->update('update costs set description = null, version = version + 1 where id = ?', [$cost]), (string) $owner->id);

    // Výmaz náklad změnil i ve verzi. Konflikt verze by popis nechal ve vstupu příkazu, proto rozhodne napřed vymazaný zákazník.
    expect(array_column($results, 'code'))->toBe(['person_erased'])
        ->and(storedInput(CorrectCost::class)['description'])->toBeNull()
        ->and((array) DB::connection(Connections::OWNER)->table('costs')->where('id', $cost)->first(['description', 'version']))->toBe(['description' => null, 'version' => 2]);
});

it('odmítnutí nabídky, které neprojde a zákazníka samo nezamyká, na souběžný výmaz počká a důvod neuloží', function () {
    [$company] = Companies::two();
    $quote = Quotes::create($company, '+420777000111');
    $id = Jobs::load($company, Quotes::load($company, $quote)->job_id)->customer_person_id;

    // Řemeslník za zákazníka neodpovídá, akce skončí dřív, než na zákazníka sáhne. Zamkne ho až jádro příkazů, než
    // rozhodne, jestli text smí v záznamu zůstat: bez zámku by výmaz ještě neviděl.
    $results = erasureRace($company->id, $id, ['quote_decline'], function ($owner) use ($id): void {
        $owner->select('select id from persons where id = ? for update', [$id]);
        $owner->table('persons')->where('id', $id)->update(['display_name' => null, 'erased_at' => now()]);
    }, $quote);

    expect(array_column($results, 'code'))->toBe([CustomerAnswer::CUSTOMER_ONLY])
        ->and(storedInput(DeclineQuote::class)['reason'])->toBeNull();
});

it('úprava dokumentu souběžná s výmazem počká a odmítne se, název se do záznamu neuloží', function () {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');
    $paper = CompanyActions::string(CompanyActions::run($company, new CreatePaper(null, $id, 'Záruční list', [
        ['type' => 'paragraph', 'slots' => ['text' => 'Dobrý den.']],
    ]), actor: Actor::tradesman($company->id, (string) Str::uuid7()))->data['paper_id'] ?? null, 'Dokument nevznikl.');

    // Rozběhnutý výmaz dokument už smazal, úprava ho ještě viděla a čeká na člověka.
    $results = erasureRace($company->id, $id, ['paper_edit'], function ($owner) use ($id, $paper): void {
        $owner->select('select id from persons where id = ? for update', [$id]);
        $owner->table('persons')->where('id', $id)->update(['display_name' => null, 'erased_at' => now()]);
        $owner->table('paper_versions')->where('paper_id', $paper)->delete();
        $owner->table('papers')->where('id', $paper)->delete();
    }, $paper);

    expect(array_column($results, 'code'))->toBe(['person_erased'])
        ->and(storedInput(EditPaper::class)['title'])->toBeNull();
});

it('záznam Zápisníku o člověku souběžný s výmazem počká a odmítne se, text se do záznamu neuloží', function () {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');
    $member = Companies::user();
    Companies::addMember($company, $member);

    $results = erasureRace($company->id, $id, ['note'], function ($owner) use ($id): void {
        $owner->select('select id from persons where id = ? for update', [$id]);
        $owner->table('persons')->where('id', $id)->update(['display_name' => null, 'erased_at' => now()]);
    }, userId: (string) $member->id);

    expect(array_column($results, 'code'))->toBe(['person_erased'])
        ->and(storedInput(AddNotebookEntry::class)['text'])->toBeNull()
        ->and(DB::connection(Connections::OWNER)->table('notebook_entries')->count())->toBe(0);
});

it('výmaz počká na zápis, který k témuž záznamu Zápisníku právě doplňuje dalšího člověka, a smaže záznam i s vazbami', function () {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');
    $neighbour = People::create($company, 'Petr Soused', '+420777000222');
    $member = Companies::user();
    Companies::addMember($company, $member);
    $entry = CompanyActions::string(CompanyActions::run($company, new AddNotebookEntry('Nápady', 'Horáková chce plot', null, null, null, 'conversation', personIds: [$id]),
        actor: Actor::tradesman($company->id, (string) $member->id))->data['entry_id'] ?? null, 'Záznam nevznikl.');

    // Rozběhnutý zápis téže věci o sousedovi drží záznam a jeho vazbu ještě nikdo nevidí. Bez zámku záznamu by ji výmaz
    // nesmazal a spadl by na cizím klíči.
    $results = erasureRace($company->id, $id, ['erase'], function ($owner) use ($company, $entry, $neighbour): void {
        $owner->select('select id from notebook_entries where id = ? for update', [$entry]);
        $owner->table('notebook_entry_people')->insert(['id' => (string) Str::uuid7(), 'company_id' => $company->id, 'entry_id' => $entry, 'person_id' => $neighbour]);
    });

    $owner = DB::connection(Connections::OWNER);
    expect($results)->toBe([['outcome' => 'ok', 'code' => null, 'erased' => true]])
        ->and($owner->table('notebook_entries')->count())->toBe(0)
        ->and($owner->table('notebook_entry_people')->count())->toBe(0);
});

it('nový koncept faktury a úprava konceptu souběžné s výmazem zákazníka počkají a odmítnou se', function (string $action, bool $direct = false) {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($company, $id);
    $draft = Issuing::draft($company, [DraftRevisions::line()], $direct
        ? CompanyActions::string(CompanyActions::run($company, CreateDocumentDraft::forPerson($id, 'invoice'))->data['document_id'] ?? null, 'Koncept nevznikl.')
        : DocumentDrafts::create($company, job: $job));

    // Koncept výmaz smaže; úprava ho už přečetla a čeká na zákazníka dřív, než by koncept zamkla (jinak deadlock).
    $results = erasureRace($company->id, $id, [$action], function ($owner) use ($id): void {
        $owner->select('select id from persons where id = ? for update', [$id]);
        $owner->table('persons')->where('id', $id)->update(['display_name' => null, 'erased_at' => now()]);
    }, $action === 'invoice_draft' ? $job : $draft, function ($owner) use ($draft): void {
        $owner->statement("set local lock_timeout = '500ms'");
        $owner->table('document_lines')->where('document_id', $draft)->delete();
        $owner->table('documents')->where('id', $draft)->delete();
    });

    expect(array_column($results, 'code'))->toBe(['person_erased'])
        ->and(DB::connection(Connections::OWNER)->table('documents')->count())->toBe(0);
    if ($action === 'invoice_lines') {
        $inputs = DB::connection(Connections::OWNER)->table('action_invocations')->where('command_type', ReviseInvoiceDraft::class)->orderBy('id')->pluck('input');
        expect(json_decode($inputs->last(), true)['lines'])->toBeNull();
    }
})->with(['založení' => ['invoice_draft'], 'úprava u zakázky' => ['invoice_lines'], 'úprava přímo na člověka' => ['invoice_lines', true]]);

it('vystavení odmítnuté kvůli odhadnuté sazbě počká na výmaz a název položky v důvodu nenechá', function () {
    [$company] = Companies::two();
    DraftRevisions::payer($company);
    $id = People::create($company, 'Jana Horáková', '+420777000111');
    $draft = Issuing::draft($company, [DraftRevisions::line('standard', 'Koupelna u Horákové', estimated: true)], DocumentDrafts::create($company, job: Jobs::create($company, $id)));

    $results = erasureRace($company->id, $id, ['invoice_issue'], function ($owner) use ($id): void {
        $owner->select('select id from persons where id = ? for update', [$id]);
        $owner->table('persons')->where('id', $id)->update(['display_name' => null, 'erased_at' => now()]);
    }, $draft);

    expect(array_column($results, 'code'))->toBe(['document_incomplete'])
        ->and(DB::connection(Connections::OWNER)->table('action_invocations')->where('command_type', IssueDocument::class)->pluck('reason')->all())->toBe([null]);
});

it('výmaz počká na rozběhnuté vystavení konceptu a vystavený doklad nechá', function () {
    [$company] = Companies::two();
    // Řada faktur už existuje, vystavení z ní vezme další číslo.
    DocumentDrafts::take($company);
    $id = People::create($company, 'Jana Horáková', '+420777000111');
    $draft = Issuing::draft($company, [DraftRevisions::line()], DocumentDrafts::create($company, job: Jobs::create($company, $id)));

    $results = erasureRace($company->id, $id, ['erase'],
        fn ($owner) => $owner->select('select id from documents where id = ? for no key update', [$draft]),
        whileWaiting: function ($owner) use ($draft): void {
            $owner->statement('set local session_replication_role = replica');
            $owner->update('update documents set '.DocumentDrafts::issued(['series_id' => '(select id from number_series limit 1)', 'number' => '2']).' where id = ?', [$draft]);
        });

    expect(array_column($results, 'outcome'))->toBe(['ok'])
        ->and(DocumentDrafts::load($company, $draft)->state)->toBe(Document::ISSUED)
        ->and(DraftRevisions::stored($company, $draft))->toHaveCount(1);
});
