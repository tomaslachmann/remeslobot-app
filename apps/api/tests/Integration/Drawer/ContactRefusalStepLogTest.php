<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\RefuseContact\RefuseContactTool;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApiContract;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Šev 1 (#1038 část 3, ř. 41 checklistu, varianta b): zapnutí i zrušení zákazu kontaktu je krok „udělal“ v deníku
 * Co udělala Bára, s místností zákazníka a původem (tah a volání akce), stejně jako zpráva parťáka. Aplikace krok
 * pozná podle `change`, ne podle textu. Tah s fake modelem jde skutečným režimem zákazník; kroky tahu se zapisují
 * mimo transakci testu, proto čistá databáze.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->room = (string) Rooms::sms($this->firm, '+420777123456', 'Už mi prosím nepište.')->roomId;
});

afterEach(fn () => Turns::repairInserts());

/** Tah zákazníka, ve kterém Bára zavolá `refuse_contact(refused)`. */
function refusalStepTurn(mixed $test, bool $refused): void
{
    FakeModel::swap([Reply::withToolCall(RefuseContactTool::NAME, ['refused' => $refused], id: 'call_refuse'), Reply::withText('Rozumím.'), ReplyTurns::forcedFails()]);
    Turns::run($test->firm, $test->room);
}

/** @return list<array<string, mixed>> kroky deníku se změnou, jak je čte vlastník přes API, od nejnovějšího */
function refusalStepRows(mixed $test): array
{
    $response = $test->withToken($test->token)->getJson("/api/companies/{$test->company}/drawer/steps")->assertOk();
    ApiContract::matches($response, 'GET', '/companies/{company}/drawer/steps');

    return array_values(array_filter($response->json('items'), fn (array $row) => isset($row['change'])));
}

/** Krok se změnou `$change` v databázi a příkaz, který ho způsobil. */
function refusalStepOrigin(mixed $test, string $change): array
{
    return CompanyContext::run($test->firm->id, function () use ($change) {
        $step = AssistantStep::query()->where('result->change', $change)->sole();

        return ['turn_id' => $step->turn_id, 'command' => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type')];
    });
}

it('„nepište mi“ a „zase pište“: oba kroky jsou v deníku s místností, zákazníkem a původem', function () {
    $customer = (string) CompanyContext::run($this->firm->id, fn () => RoomCustomer::of($this->room));

    refusalStepTurn($this, true);
    Rooms::sms($this->firm, '+420777123456', 'Klidně mi zase pište.');
    refusalStepTurn($this, false);
    $rows = refusalStepRows($this);
    // Tahy strany zákazníka v pořadí; jiné režimy (třeba Hlídač) krok zákazu nezapisují.
    [$first, $second] = array_values(array_map(fn (object $turn) => $turn->id, array_filter(Turns::all($this->firm), fn (object $turn) => $turn->mode === AssistantMode::Customer->value)));

    expect(array_column($rows, 'change'))->toBe(['contact_allowed', 'contact_refused'])
        ->and($rows[0])->toMatchArray(['kind' => 'did', 'command' => null, 'command_outcome' => null, 'proposal' => null, 'message' => null, 'room_id' => $this->room])
        ->and($rows[1])->toMatchArray(['kind' => 'did', 'room_id' => $this->room])
        ->and(array_column(array_column($rows, 'customer'), 'id'))->toBe([$customer, $customer])
        ->and(refusalStepOrigin($this, 'contact_refused'))->toBe(['turn_id' => $first, 'command' => SetContactRefusal::class])
        ->and(refusalStepOrigin($this, 'contact_allowed'))->toBe(['turn_id' => $second, 'command' => SetContactRefusal::class]);
});

it('stejný stav znovu krok nepřidá: deník má jen skutečnou změnu', function () {
    refusalStepTurn($this, true);
    Rooms::sms($this->firm, '+420777123456', 'Opravdu mi už nepište.');
    refusalStepTurn($this, true);

    expect(array_column(refusalStepRows($this), 'change'))->toBe(['contact_refused']);
});

it('selhání zápisu kroku tah nezastaví: zákaz platí, chyba se nahlásí a tah doběhne bez kroku', function () {
    Turns::breakInserts('assistant_steps', 'did');
    Exceptions::fake();

    refusalStepTurn($this, true);
    $turns = array_filter(Turns::all($this->firm), fn (object $turn) => $turn->mode === AssistantMode::Customer->value);

    Exceptions::assertReported(QueryException::class);
    expect(array_column($turns, 'state'))->toBe(['done'])
        ->and(CompanyContext::run($this->firm->id, fn () => Person::query()->findOrFail((string) RoomCustomer::of($this->room))->contact_refused))->toBeTrue()
        ->and(CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->where('kind', 'did')->count()))->toBe(0);
});
