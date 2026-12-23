<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\ProposeOverageCap\ProposeOverageCapTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\SetOverageCap\SetOverageCapCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Subscriptions\Actions\ChooseBillingPeriod;
use App\Domain\Subscriptions\Overview\AccountOverview;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;
use Tests\Support\Subscriptions;

/*
 * Strop doplatku přes Báru (#1637, story #82 UC-8) šev tahu s fake modelem: řemeslník řekne částku, `propose_overage_cap`
 * založí kartu s podpisem a nový strop ukáže přehled účtu (čte ho obrazovka Účet i Bára). Výchozí strop je 200 Kč.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „strop 300“ (i s povolenou oblastí) | karta „Změnit strop doplatku z 200 Kč na 300 Kč měsíčně?“ s podpisem; do souhlasu platí 200 Kč |
 * | souhlas s podpisem | Účet ukáže 300 Kč, událost `subscription.overage_cap_changed`; strop druhé firmy beze změny |
 * | souhlas bez podpisu / podepsaný cizím klíčem | strop beze změny |
 * | jiná částka, když karta čeká | nová karta nahradí čekající |
 * | táž částka podruhé | druhá karta nevznikne |
 * | strop, který už platí | karta nevznikne; čekající karta se stáhne |
 * | nula | karta nevznikne, Bára dostane, že strop musí být kladná částka |
 * | záporná částka, zlomek haléře | karta nevznikne, Bára dostane společnou radu, jak částku poslat |
 * | předplatné se mezi kartou a souhlasem změnilo | karta neprojde, strop beze změny |
 * | firma bez předplatného | karta nevznikne |
 * | zákazník | nástroj nemá (`ToolCatalogTest`) |
 *
 * Strop pod utraceným doplatkem čeká na počítání doplatku: TODO(#321).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Subscriptions::start($this->scene->company);
    Turns::drainEvents();
    $this->key = DeviceKey::registeredFor($this->scene->workerId);
    // Řemeslník napíše větu a Bára zavolá nástroj; vrátí výsledek nástroje [text, chyba].
    $this->propose = function (int|float $cap, string $said = 'Zvedni strop doplatku na 300.'): array {
        $model = TradesmanTurns::ask($this->scene, $said, [
            Reply::withToolCall(ProposeOverageCapTool::NAME, ['overage_cap' => $cap], id: 'call_cap'),
            Reply::withText('Potvrď mi to ještě v telefonu.'),
        ]);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetOverageCapCommand::NAME])
        ->orderBy('created_at')->orderByRaw('(status = ?) desc', ['withdrawn'])->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'signed' => $card->requires_signature, 'payload' => json_decode($card->payload, true), 'hash' => $card->payload_hash])->all());
    // Řemeslník čekající kartu schválí klíčem `$key`, nebo bez podpisu.
    $this->approve = function (?DeviceKey $key): void {
        $card = array_values(array_filter(($this->cards)(), fn (array $card) => $card['outcome'] === null))[0];
        $signature = $key?->sign(ProposalSignature::message($this->scene->company->id, $card['id'], $card['hash'], ['decision' => 'approve']));
        Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => 'approve'], $signature === null ? null : new DeviceSignature($card['hash'], $signature));
        Turns::drainEvents();
    };
    // Strop, jak ho ukáže Účet.
    $this->cap = fn (): int => CompanyContext::run($this->scene->company->id, fn () => app(AccountOverview::class)->of(Company::current())->overageCap);
});

afterEach(fn () => Turns::repairInserts());

it('„strop 300“: karta s podpisem, do souhlasu platí dosavadní strop, i s povolenou oblastí', function (bool $granted) {
    GrantedAreas::install($granted);

    $result = ($this->propose)(300);
    [$card] = ($this->cards)();

    expect($card['payload']['text'])->toBe('Změnit strop doplatku z 200 Kč na 300 Kč měsíčně?')
        ->and($card['payload']['command']['input'])->toEqual(['overage_cap' => 30_000, 'expected_version' => 1])
        ->and($card['signed'])->toBeTrue()
        ->and($card['outcome'])->toBeNull()
        ->and($result)->toBe([CardInResults::said($card['payload']['text']), false])
        ->and(($this->cap)())->toBe(20_000);
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('po souhlasu s podpisem ukáže Účet nový strop; strop jiné firmy se nezmění', function () {
    $other = Companies::create('Cizí firma');
    Subscriptions::start($other);
    ($this->propose)(300);

    ($this->approve)($this->key);

    expect(($this->cap)())->toBe(30_000)
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Approved->value)
        ->and(array_column(CompanyActions::events($this->scene->company, 'subscription.overage_cap_changed'), 'payload'))->toEqual([['overage_cap' => 30_000, 'version' => 2]])
        ->and(Subscriptions::of($other)->overage_cap)->toBe(20_000);
});

it('souhlas bez platného podpisu strop nezmění', function (?Closure $key) {
    ($this->propose)(300);

    ($this->approve)($key === null ? null : $key());

    expect(($this->cap)())->toBe(20_000)
        ->and(CompanyActions::events($this->scene->company, 'subscription.overage_cap_changed'))->toBe([]);
})->with(['bez podpisu' => [null], 'klíč cizího zařízení' => [fn (): DeviceKey => DeviceKey::registeredFor(Companies::user()->id)]]);

it('jiná částka nahradí čekající kartu, táž částka druhou nezaloží', function () {
    ($this->propose)(300);
    ($this->propose)(300, 'Tak ten strop na 300.');
    $second = ($this->propose)(450.5, 'Vlastně 450,50.');

    expect(array_map(fn (array $card) => [$card['payload']['command']['input']['overage_cap'], $card['outcome']], ($this->cards)()))
        ->toBe([[30_000, SettlementOutcome::Withdrawn->value], [45_050, null]])
        ->and($second)->toBe([CardInResults::said('Změnit strop doplatku z 200 Kč na 450,50 Kč měsíčně?', ProposeDecision::PENDING.' '.CommandCards::REPLACED), false]);
});

it('strop, který už platí: karta nevznikne a čekající se stáhne', function () {
    $alone = ($this->propose)(200, 'Dej strop 200.');
    $none = ($this->cards)();
    ($this->propose)(300);

    $back = ($this->propose)(200, 'Ne, nech to na 200.');

    expect($alone)->toBe([ProposeOverageCapTool::NOT_PROPOSED.'Strop doplatku už takový je.', true])
        ->and($none)->toBe([])
        ->and($back)->toBe([ProposeOverageCapTool::WITHDRAWN, false])
        ->and(array_column(($this->cards)(), 'outcome'))->toBe([SettlementOutcome::Withdrawn->value])
        ->and(($this->cap)())->toBe(20_000);
});

it('částka, která není kladná nebo nejde převést, kartu nezaloží', function (int|float $cap, string $why) {
    expect(($this->propose)($cap))->toBe([ProposeOverageCapTool::NOT_PROPOSED.$why, true])
        ->and(($this->cards)())->toBe([]);
})->with([
    'nula' => [0, 'Strop doplatku musí být kladná částka.'],
    'záporná' => [-300, MoneyInput::INVALID],
    'zlomek haléře' => [300.005, MoneyInput::INVALID],
]);

it('předplatné změněné mezi kartou a souhlasem: karta neprojde a strop zůstane', function () {
    ($this->propose)(300);
    $subscription = Subscriptions::of($this->scene->company);
    CompanyActions::run($this->scene->company, new ChooseBillingPeriod($subscription->id, 'year', $subscription->version), actor: $this->scene->tradesman());

    ($this->approve)($this->key);

    expect(($this->cap)())->toBe(20_000)
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Failed->value);
});

it('kartu mimo rozhovor, se zastaralou verzí nebo s polem navíc příkaz nepřijme', function (string $subject, array $change, string $code) {
    $check = fn () => CompanyContext::run($this->scene->company->id, fn () => app(SetOverageCapCommand::class)
        ->validate(['overage_cap' => 30_000, 'expected_version' => 1, ...$change], new SubjectRef($subject, $this->scene->workerId)));

    expect($check)->toThrow(fn (Rejection $rejection) => expect($rejection->reasonCode)->toBe($code));
})->with([
    'mimo rozhovor' => [RoomSubject::NAME, [], 'invalid_subject'],
    'zastaralá verze' => [ConversationSubject::NAME, ['expected_version' => 0], 'stale_version'],
    'pole navíc' => [ConversationSubject::NAME, ['currency' => 'EUR'], 'invalid_payload'],
]);

it('firma bez předplatného kartu nedostane', function () {
    DB::connection(Connections::OWNER)->table('subscriptions')->where('company_id', $this->scene->company->id)->delete();

    expect(($this->propose)(300))->toBe([ProposeOverageCapTool::NOT_PROPOSED.'Firma nemá předplatné.', true])
        ->and(($this->cards)())->toBe([]);
});
