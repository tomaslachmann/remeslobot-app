<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;

/*
 * Šev 1 (#291): přihrádka Co udělala Bára. Deník kroků parťáka od nejnovějšího, jen ke čtení; vrátit
 * jde jen zprávu, která k zákazníkovi ještě neodešla, a vrací se stejným příkazem jako v místnosti
 * (#464). Kroky tu zapisuje test tak, jak je zapisuje exekutor návrhů a deník zpráv; skutečný běh
 * exekutora je v `tests/Integration/Drawer/StepLogUndoTest.php`.
 */

beforeEach(function () {
    Proposals::registerTestModules();
    // Odchozí zprávy jsou skutečné (fronta a dispečer), ne záznam z testu: deník čte jejich stav.
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at('2026-11-03 10:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
});

afterEach(fn () => Outbound::resetClock());

/** Deník, jak ho čte přihlášený řemeslník. */
function drawerSteps(mixed $test, array $query = [], ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company).'/drawer/steps?'.http_build_query($query));
}

/**
 * Krok v deníku bez místa v čím rozhovoru; vrátí jeho ID.
 *
 * @param  array<string, mixed>|null  $result
 */
function drawerOrphanStep(Company $company, StepKind $kind, ?string $proposalId = null, ?string $command = null, ?array $result = null): string
{
    return (string) CompanyActions::run($company, new RecordStep($kind, $proposalId, $command, $result))->data['step_id'];
}

/**
 * Krok v deníku a jeho místo v rozhovoru uživatele `$userId` (bez něj přihlášeného řemeslníka; záznam
 * `step_ref`); vrátí ID kroku.
 *
 * @param  array<string, mixed>|null  $result
 */
function drawerStep(mixed $test, StepKind $kind, ?string $proposalId = null, ?string $command = null, ?array $result = null, ?string $userId = null): string
{
    $step = drawerOrphanStep($test->firm, $kind, $proposalId, $command, $result);
    Conversations::append(Actor::system($test->firm->id), $userId ?? $test->user->id, 'step_ref', [], stepId: $step);

    return $step;
}

/**
 * Schválená odpověď parťáka, která čeká ve frontě, a krok exekutora k ní tak, jak ho exekutor zapíše
 * (zprávu do něj doplní deník zpráv až se změnou stavu); vrátí ID zprávy.
 */
function drawerQueuedReply(mixed $test, array $customer): string
{
    $proposal = Proposals::approval($test->firm, $customer['room'], ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'Ozvu se zítra.'], 'reply_to_input_id' => $customer['input'],
    ]]);
    $reply = new ApprovedReply($proposal, ['text' => 'Ozvu se zítra.'], $test->user->id);
    $message = Outbound::queued($test->firm, Outbound::send($test->firm, $customer['room'], $reply, InitiatedBy::Reply, $customer['input']))->id;
    drawerStep($test, StepKind::Did, $proposal, 'customer_reply', ['outcome' => 'ok', 'reason' => null]);

    return $message;
}

/** Údaj na dlaždici Co udělala Bára ve vstupu do šuplíku, jak ho vidí řemeslník s tokenem `$token` (bez něj přihlášený). */
function drawerStepsTile(mixed $test, ?string $token = null): ?int
{
    return collect($test->withToken($token ?? $test->token)->getJson("/api/companies/{$test->company}/drawer")->assertOk()->json('sections'))->firstWhere('name', 'step_log')['count'];
}

/** Řemeslník ťukne „Vrátit“ u zprávy z řádku deníku, jak to posílá telefon. */
function drawerStepUndo(mixed $test, array $row): TestResponse
{
    return $test->withToken($test->token)
        ->postJson("/api/companies/{$test->company}/rooms/{$row['message']['room_id']}/messages/{$row['message']['id']}/undo", [], IdempotencyKey::header());
}

it('místnost kroku bere ze zprávy, pak z návrhu a teprve pak z `room_id` ve výsledku kroku (#1038)', function () {
    $first = Outbound::customer($this->firm, 'sms');
    $second = Outbound::customer($this->firm, 'sms', '+420731000222');
    $reminder = Outbound::queued($this->firm, Outbound::send($this->firm, $first['room'], new ReminderTemplate, InitiatedBy::Assistant))->id;
    $approval = Proposals::approval($this->firm, $first['room']);
    // Výsledek kroku ukazuje jinam: zpráva i návrh mají přednost.
    $ofMessage = drawerStep($this, StepKind::Did, result: ['message_id' => $reminder, 'room_id' => $second['room'], 'status' => 'queued']);
    $ofProposal = drawerStep($this, StepKind::Did, $approval, 'test_command', ['outcome' => 'ok', 'reason' => null, 'room_id' => $second['room']]);
    $ofResult = drawerStep($this, StepKind::Did, result: ['room_id' => $second['room'], 'change' => 'contact_refused']);

    $log = drawerSteps($this)->assertOk();
    $rows = collect($log->json('items'))->keyBy('id');

    ApiContract::matches($log, 'GET', '/companies/{company}/drawer/steps');
    expect([$rows[$ofMessage]['room_id'], $rows[$ofProposal]['room_id'], $rows[$ofResult]['room_id']])->toBe([$first['room'], $first['room'], $second['room']])
        ->and($rows[$ofResult]['change'])->toBe('contact_refused')
        ->and($rows[$ofMessage])->not->toHaveKey('change');
});

it('vypíše kroky od nejnovějšího se stálými hodnotami, návrhem, zákazníkem a zprávou', function () {
    $customer = Outbound::customer($this->firm, 'sms');
    $approval = Proposals::approval($this->firm, $customer['room']);
    $proposed = drawerStep($this, StepKind::Proposed, $approval);
    Outbound::at('2026-11-03 10:05');
    $did = drawerStep($this, StepKind::Did, $approval, 'test_command', ['outcome' => 'ok', 'reason' => null]);
    $reminder = Outbound::queued($this->firm, Outbound::send($this->firm, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant))->id;
    Outbound::dispatch('2026-11-03 10:10');
    $sent = drawerStep($this, StepKind::Did, result: ['message_id' => $reminder, 'room_id' => $customer['room'], 'initiated_by' => 'assistant', 'status' => 'sent']);

    $log = drawerSteps($this)->assertOk();

    ApiContract::matches($log, 'GET', '/companies/{company}/drawer/steps');
    expect($log->json('items.*.id'))->toBe([$sent, $did, $proposed])
        ->and($log->json('count'))->toBe(3)
        ->and($log->json('next_cursor'))->toBeNull()
        ->and($log->json('items.0'))->toMatchArray(['kind' => 'did', 'at' => '2026-11-03T10:10:00+01:00', 'command' => null, 'command_outcome' => null, 'proposal' => null, 'room_id' => $customer['room']])
        ->and($log->json('items.0.customer.name'))->toBe('Jan Novák')
        ->and($log->json('items.0.message'))->toBe([
            'id' => $reminder, 'room_id' => $customer['room'], 'channel' => 'sms', 'template' => 'test_reminder', 'status' => 'sent', 'status_reason' => null, 'undo_until' => null,
        ])
        ->and($log->json('items.1'))->toMatchArray(['kind' => 'did', 'command' => 'test_command', 'command_outcome' => 'ok', 'proposal' => ['id' => $approval, 'type' => 'approval', 'outcome' => null], 'room_id' => $customer['room'], 'message' => null])
        ->and($log->json('items.1.customer.name'))->toBe('Jan Novák')
        ->and($log->json('items.2'))->toMatchArray(['kind' => 'proposed', 'at' => '2026-11-03T10:00:00+01:00', 'command' => null, 'message' => null]);
});

it('příkaz, který brána nebo akce odmítla, je „zahodil“ s výsledkem příkazu', function (string $outcome) {
    $customer = Outbound::customer($this->firm, 'sms');
    drawerStep($this, StepKind::Discarded, Proposals::approval($this->firm, $customer['room']), 'test_command', ['outcome' => $outcome, 'reason' => 'Zeď 22–06.']);

    expect(drawerSteps($this)->json('items.0'))->toMatchArray(['kind' => 'discarded', 'command' => 'test_command', 'command_outcome' => $outcome]);
})->with(['rejected', 'rejected_hard_limit']);

it('step_kind vybere jen jeden druh kroků a count je počet výběru', function () {
    $did = drawerStep($this, StepKind::Did);
    Outbound::at('2026-11-03 10:01');
    drawerStep($this, StepKind::Proposed);
    Outbound::at('2026-11-03 10:02');
    $discarded = drawerStep($this, StepKind::Discarded);

    $only = drawerSteps($this, ['step_kind' => 'discarded'])->assertOk();

    expect($only->json('items.*.id'))->toBe([$discarded])->and($only->json('count'))->toBe(1)
        ->and(drawerSteps($this, ['step_kind' => 'did'])->json('items.*.id'))->toBe([$did]);
});

it('deník stránkuje kurzorem, stránky na sebe navazují a cizí kurzor dá prázdnou stránku', function () {
    $ids = [];
    foreach (range(1, 5) as $minute) {
        Outbound::at(sprintf('2026-11-03 10:%02d', $minute));
        $ids[] = drawerStep($this, StepKind::Did);
    }

    $first = drawerSteps($this, ['limit' => 2])->assertOk();
    $second = drawerSteps($this, ['limit' => 2, 'cursor' => $first->json('next_cursor')])->assertOk();
    $last = drawerSteps($this, ['limit' => 2, 'cursor' => $second->json('next_cursor')])->assertOk();
    $unknown = drawerSteps($this, ['cursor' => (string) Str::uuid7()])->assertOk();

    expect($first->json('items.*.id'))->toBe([$ids[4], $ids[3]])
        ->and($first->json('next_cursor'))->toBe($ids[3])
        ->and($second->json('items.*.id'))->toBe([$ids[2], $ids[1]])
        ->and($last->json('items.*.id'))->toBe([$ids[0]])
        ->and($last->json('next_cursor'))->toBeNull()
        ->and($last->json('count'))->toBe(5)
        ->and($unknown->json('items'))->toBe([])
        ->and($unknown->json('days'))->toBe([]);
});

it('days nese u každého dne na stránce počet kroků výběru za celý den firmy, i za hranicí stránky', function () {
    Outbound::at('2026-11-02 23:50');
    $yesterday = drawerStep($this, StepKind::Did);
    // V pásmu firmy je už 3. 11., v UTC ještě 2. 11.
    Outbound::at('2026-11-03 00:30');
    drawerStep($this, StepKind::Did);
    Outbound::at('2026-11-03 10:01');
    drawerStep($this, StepKind::Proposed);
    Outbound::at('2026-11-03 10:02');
    drawerStep($this, StepKind::Did);
    // Krok bez místa v mém rozhovoru se nepočítá.
    drawerOrphanStep($this->firm, StepKind::Did);

    $all = drawerSteps($this, ['limit' => 2])->assertOk();
    $did = drawerSteps($this, ['step_kind' => 'did', 'limit' => 1])->assertOk();
    $didLast = drawerSteps($this, ['step_kind' => 'did', 'limit' => 2, 'cursor' => $did->json('next_cursor')])->assertOk();

    ApiContract::matches($all, 'GET', '/companies/{company}/drawer/steps');
    expect($all->json('days'))->toBe([['date' => '2026-11-03', 'count' => 3]])
        ->and($did->json('days'))->toBe([['date' => '2026-11-03', 'count' => 2]])
        ->and($didLast->json('items.1.id'))->toBe($yesterday)
        ->and($didLast->json('days'))->toBe([['date' => '2026-11-03', 'count' => 2], ['date' => '2026-11-02', 'count' => 1]]);
});

it('stránka, na které zbývá přesně limit kroků, další stránku nenabídne', function () {
    $ids = [];
    foreach (range(1, 2) as $minute) {
        Outbound::at(sprintf('2026-11-03 10:%02d', $minute));
        $ids[] = drawerStep($this, StepKind::Did);
    }

    $page = drawerSteps($this, ['limit' => 2])->assertOk();

    expect($page->json('items.*.id'))->toBe([$ids[1], $ids[0]])
        ->and($page->json('next_cursor'))->toBeNull();
});

it('kroky se stejným časem stránky nezdvojí ani nevynechají', function () {
    $ids = [drawerStep($this, StepKind::Did), drawerStep($this, StepKind::Proposed), drawerStep($this, StepKind::Discarded)];
    rsort($ids);

    $first = drawerSteps($this, ['limit' => 2])->assertOk();
    $second = drawerSteps($this, ['limit' => 2, 'cursor' => $first->json('next_cursor')])->assertOk();

    expect([...$first->json('items.*.at'), ...$second->json('items.*.at')])->each->toBe('2026-11-03T10:00:00+01:00')
        ->and([...$first->json('items.*.id'), ...$second->json('items.*.id')])->toBe($ids)
        ->and($second->json('next_cursor'))->toBeNull();
});

it('špatný druh, kurzor a počet mimo meze jsou chyba požadavku', function (array $query) {
    drawerSteps($this, $query)->assertUnprocessable();
})->with([
    'druh, který není' => [['step_kind' => 'done']],
    'kurzor, který není krok' => [['cursor' => 'včera']],
    'nula kroků' => [['limit' => 0]],
    'moc kroků' => [['limit' => 51]],
]);

it('schválenou odpověď, která čeká, vrátím z deníku stejně jako v místnosti a pak už vrátit nejde', function () {
    $message = drawerQueuedReply($this, Outbound::customer($this->firm, 'sms'));
    $row = drawerSteps($this)->json('items.0');

    $undone = drawerStepUndo($this, $row)->assertOk();
    $after = drawerSteps($this)->json('items.0');

    expect($row['message'])->toMatchArray(['id' => $message, 'status' => 'queued', 'undo_until' => '2026-11-03T09:01:00.000000Z'])
        ->and($undone->json('status'))->toBe('undone')
        ->and($after['message'])->toMatchArray(['status' => 'undone', 'undo_until' => null])
        ->and(drawerStepUndo($this, $after)->assertOk()->json('status'))->toBe('undone');
});

it('zprávu, která už odešla, ani zprávu kanálem bez okna na vrácení z deníku vrátit nejde', function () {
    drawerQueuedReply($this, Outbound::customer($this->firm, 'sms'));
    Outbound::dispatch('2026-11-03 10:02');
    $sent = drawerSteps($this)->json('items.0');
    Outbound::at('2026-11-03 10:05');
    drawerQueuedReply($this, Outbound::customer($this->firm, 'storefront', '+420777123456'));
    $storefront = drawerSteps($this)->json('items.0');

    expect($sent['message'])->toMatchArray(['status' => 'sent', 'undo_until' => null])
        ->and(drawerStepUndo($this, $sent)->assertUnprocessable()->json('code'))->toBe('already_dispatched')
        ->and($storefront['message'])->toMatchArray(['channel' => 'storefront', 'undo_until' => null]);
});

it('deník i dlaždice mají jen kroky z mého rozhovoru: kolega ani majitel kroky z cizího rozhovoru nevidí', function () {
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->firm, $colleague, 'member');
    $customer = Outbound::customer($this->firm, 'sms');
    $mine = drawerStep($this, StepKind::Did);
    Outbound::at('2026-11-03 10:01');
    $theirs = drawerStep($this, StepKind::Discarded, userId: $colleague->id);
    Outbound::at('2026-11-03 10:02');
    // Karta u zákazníka, kterou má v rozhovoru jen kolega: její kroky jsou jen jeho, i když návrh vidí každý člen.
    $card = Proposals::approval($this->firm, $customer['room']);
    Conversations::append(Actor::system($this->firm->id), $colleague->id, 'proposal_ref', [], proposalId: $card);
    $cardStep = drawerOrphanStep($this->firm, StepKind::Proposed, $card);
    Outbound::at('2026-11-03 10:03');
    // Zpráva bez návrhu nemá místo v ničím rozhovoru (otázka pro zakladatele, platí pro Dny i deník).
    drawerOrphanStep($this->firm, StepKind::Did, result: ['message_id' => (string) Str::uuid7(), 'status' => 'sent']);

    expect(drawerSteps($this)->json('items.*.id'))->toBe([$mine])
        ->and(drawerSteps($this)->json('count'))->toBe(1)
        ->and(drawerStepsTile($this))->toBe(1)
        ->and(drawerSteps($this, token: $colleagueToken)->json('items.*.id'))->toBe([$cardStep, $theirs])
        ->and(drawerStepsTile($this, $colleagueToken))->toBe(2);
});

it('dlaždice Co udělala Bára nese počet kroků z mého rozhovoru', function () {
    $empty = drawerStepsTile($this);
    drawerStep($this, StepKind::Did);
    drawerOrphanStep($this->firm, StepKind::Proposed);

    expect($empty)->toBe(0)->and(drawerStepsTile($this))->toBe(1);
});

it('firma A nedostane nic z firmy B ani přes ID firmy B', function () {
    drawerStep($this, StepKind::Did);
    ['token' => $foreignToken, 'company' => $foreign] = CompanyDetailsApi::owner($this);

    expect(drawerSteps($this, token: $foreignToken, company: $foreign)->assertOk()->json('items'))->toBe([])
        ->and(drawerSteps($this, token: $foreignToken, company: $foreign)->json('count'))->toBe(0);
    drawerSteps($this, company: $foreign)->assertNotFound();
});

it('deník vrátí druh přístupu jen u vypnutí přístupu', function () {
    $id = drawerStep($this, StepKind::Did, result: ['change' => 'access_revoked', 'access' => 'calendar']);
    $other = drawerStep($this, StepKind::Did, result: ['change' => 'contact_allowed', 'access' => 'contacts']);

    $log = drawerSteps($this)->assertOk();
    ApiContract::matches($log, 'GET', '/companies/{company}/drawer/steps');
    $rows = collect($log->json('items'))->keyBy('id');
    expect($rows[$id])->toMatchArray(['change' => 'access_revoked', 'access' => 'calendar'])
        ->and($rows[$other])->not->toHaveKey('access');
});

it('krok ukáže, co řemeslník s potvrzením karty povolil (#488)', function () {
    $allowed = drawerStep($this, StepKind::Did, result: ['outcome' => 'ok', 'reason' => null, 'allowed' => ['area' => 'appointments', 'for' => 'customer']]);
    $plain = drawerStep($this, StepKind::Did, result: ['outcome' => 'ok', 'reason' => null]);

    $log = drawerSteps($this)->assertOk();
    ApiContract::matches($log, 'GET', '/companies/{company}/drawer/steps');
    $rows = collect($log->json('items'))->keyBy('id');
    expect($rows[$allowed]['allowed'])->toBe(['area' => 'appointments', 'for' => 'customer'])
        ->and($rows[$plain])->not->toHaveKey('allowed');
});
