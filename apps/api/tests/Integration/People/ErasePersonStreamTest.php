<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\MembershipState;
use App\Domain\People\Actions\EraseLateWrites;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\ErasureSteps;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversation\RecordingStream;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Po výmazu člověka načtou otevřené aplikace členů firmy rozhovor znovu (#1569): zpráva streamu `entries_erased`.
 *
 * | Kdy | Kdo zprávu dostane |
 * |---|---|
 * | potvrzený výmaz | každý aktivní člen firmy jednou; pozvaný člen a jiná firma ne |
 * | dočištění pozdních záznamů | totéž znovu |
 * | odmítnutý výmaz | nikdo |
 */
uses(CleanDatabase::class);

beforeEach(function () {
    [$this->company, $other] = Companies::two();
    $this->members = [Proposals::tradesman($this->company), Proposals::tradesman($this->company)];
    sort($this->members);
    $invited = Proposals::tradesman($this->company);
    DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $invited)->update(['state' => MembershipState::Pending->value]);
    Proposals::tradesman($other);
    $this->personId = People::create($this->company, 'Jana Testová', '+420777000111');
    RecordingStream::install();
    $this->run = fn (Action $action): Result => CompanyActions::run($this->company, $action, actor: Actor::system($this->company->id));
    $this->expected = array_map(fn (string $user): array => ['company' => $this->company->id, 'user' => $user, 'message' => ['type' => 'entries_erased']], $this->members);
    $this->sent = fn (): array => collect(RecordingStream::$published)->sortBy('user')->values()->all();
});

it('po výmazu dostane každý aktivní člen firmy jednu zprávu a ta nenese nic než druh', function () {
    expect(($this->run)(new ErasePerson($this->personId))->ok())->toBeTrue()
        ->and(($this->sent)())->toBe($this->expected);
});

it('po dočištění pozdních záznamů ji dostanou znovu', function () {
    expect(($this->run)(new ErasePerson($this->personId))->ok())->toBeTrue();
    RecordingStream::$published = [];

    expect(($this->run)(new EraseLateWrites($this->personId))->ok())->toBeTrue()
        ->and(($this->sent)())->toBe($this->expected);
});

it('odmítnutý výmaz nic nepošle', function () {
    $refusing = new class implements ErasureStep
    {
        public function name(): string
        {
            return 'refusing';
        }

        public function erase($context, $person, array $personIds): void
        {
            throw new Rejection('erasure_refused', 'Krok výmazu odmítl.');
        }
    };
    app()->instance(ErasureSteps::class, new ErasureSteps([...app(ErasureSteps::class)->all(), $refusing]));

    expect(($this->run)(new ErasePerson($this->personId))->rejectionCode(''))->toBe('erasure_refused')
        ->and(($this->sent)())->toBe([]);
});
