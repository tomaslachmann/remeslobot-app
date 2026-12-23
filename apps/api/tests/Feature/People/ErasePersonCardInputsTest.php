<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\Actions\AnswerInConversation;
use App\Domain\Proposals\Actions\AnswerProposal;
use App\Domain\Proposals\Actions\AnswerSignedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\ReplaceEditedCard;
use App\Domain\Proposals\Actions\RequestSignature;
use App\Domain\Proposals\Actions\SupersedeProposal;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Šev 1 (#1570, díl „návrhy a karty“): redakce vstupů příkazů ke kartám přes `ErasePerson`. Samotné karty hlídá
 * `ErasePersonProposalsTest`.
 *
 * | Vstup příkazu | Po výmazu zákazníka |
 * |---|---|
 * | obsah nástupce při nahrazení otázky (`SupersedeProposal`) a upravené karty (`ReplaceEditedCard`), i neplatné nahrazení | pole `null`, ve výsledku i otisk obsahu |
 * | důvod stažení (`WithdrawProposal`, `ReplaceEditedCard`) | pole `null` |
 * | odpověď na kartu, slova a zprávy řemeslníka, žádost o podpis, i odmítnuté a s neplatným podpisem | pole `null` |
 * | odmítnuté založení karty nad jeho místností (stejná už čeká) | obsah i otisk věty `null` |
 * | nahrazení karty v rozhovoru řemeslníka, kde ID vymazaného nese jen původní, nebo jen nová karta | pole `null` |
 * | ID karet, výsledek a důvod odmítnutí | beze změny |
 * | karty jiného zákazníka, jiná firma | beze změny |
 */

const CARD_INPUT_FIELDS = [
    RaiseProposal::class => ['payload', 'groupKey'],
    SupersedeProposal::class => ['replacement'],
    ReplaceEditedCard::class => ['withdrawal', 'replacement'],
    WithdrawProposal::class => ['withdrawal'],
    AnswerProposal::class => ['answer'],
    AnswerSignedProposal::class => ['answer'],
    AnswerInConversation::class => ['said', 'message'],
    AnswerCardBySentence::class => ['choice', 'said', 'message'],
    RequestSignature::class => ['said'],
];

beforeEach(function () {
    Proposals::registerTestModules();
    [$this->company, $this->other] = Companies::two();
    $this->tradesman = Proposals::tradesman($this->company);
    $this->room = Proposals::room($this->company, '+420777000111');
    $this->person = (string) Rooms::room($this->company, $this->room)->person_id;
    $this->neighbourRoom = Proposals::room($this->company, '+420777000222');
    $this->neighbour = (string) Rooms::room($this->company, $this->neighbourRoom)->person_id;
    $this->erase = function (): void {
        $result = CompanyActions::run($this->company, new ErasePerson($this->person), actor: Actor::tradesman($this->company->id, $this->tradesman));
        expect($result->ok())->toBeTrue($result->reason ?? '');
    };
});

/** @return array<string, array{type: string, input: array<string, mixed>, outcome: string, result: array<string, mixed>, reason: string|null}> */
function cardInvocations(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->whereIn('command_type', array_keys(CARD_INPUT_FIELDS))->orderBy('id')->get()
        ->mapWithKeys(fn (object $row) => [$row->id => [
            'type' => $row->command_type, 'input' => json_decode($row->input, true), 'outcome' => $row->outcome, 'result' => json_decode($row->result, true), 'reason' => $row->reason,
        ]])->all());
}

/** Každý příkaz ke kartám v místnosti `$room`, který nese slova o zákazníkovi `$name`, povedený i odmítnutý. */
function wordsOnCards(Company $company, string $tradesman, string $room, string $name): void
{
    $assistant = Actor::assistantFor($company->id, $tradesman);
    $question = fn (string $text): RaiseProposal => Proposals::make('question', ['kind' => 'text', 'text' => $text, 'options' => ['zítra']], $room);
    $approval = fn (string $text): RaiseProposal => Proposals::make('approval', ['text' => $text, 'command' => ['type' => 'test_command', 'input' => []]], $room);

    $asked = Proposals::id(Proposals::send($company, $question("Kdy můžeš k {$name}?")));
    $answered = Proposals::answer($company, $tradesman, $asked, ['option' => "{$name} nikdy"]);
    $bySentence = CompanyActions::run($company, new AnswerCardBySentence($asked, ['option' => "k {$name} nikdy"], "k {$name} nikdy", "{$name} ať počká"), actor: $assistant);
    $superseded = CompanyActions::run($company, new SupersedeProposal($asked, $question("Kdy můžeš k {$name}? Spěchá to.")), actor: $assistant);
    $orphaned = CompanyActions::run($company, new SupersedeProposal((string) Str::uuid7(), $question("Vezmeš {$name}?")), actor: $assistant);
    CompanyActions::run($company, new AnswerInConversation(Proposals::id($superseded), "{$name} vezmu zítra", message: "Dobře, {$name} vezmu zítra."), actor: $assistant);

    $card = Proposals::id(Proposals::send($company, $approval("Poslat {$name} odpověď?")));
    $signature = CompanyActions::run($company, new RequestSignature($card, "pošli to {$name}"), actor: $assistant);
    $replaced = CompanyActions::run($company, new ReplaceEditedCard($card, ['reason' => 'edited_on_card', 'facts' => ['item' => "Koupelna {$name}"]], $approval("Poslat {$name} novou odpověď?")), actor: $assistant);

    $text = "{$name} chce slevu.";
    $notice = fn (): RaiseProposal => new RaiseProposal('notice', 'room', $room, ['text' => $text], (string) Str::uuid7(), groupKey: RaiseProposal::groupKey('notice', new SubjectRef('room', $room), $text));
    $told = Proposals::id(Proposals::send($company, $notice()));
    $repeated = Proposals::send($company, $notice());
    $withdrawn = CompanyActions::run($company, new WithdrawProposal($told, withdrawal: ['reason' => 'price_basis_changed', 'facts' => ['item' => "Koupelna {$name}"]]), actor: $assistant);

    $signed = Proposals::approval($company, $room, requiresSignature: true, text: "Poslat {$name} fakturu?");
    $forged = Proposals::answer($company, $tradesman, $signed, ['text' => "{$name} ne"], new DeviceSignature(Proposals::load($company, $signed)->payload_hash, 'neplatny'));
    $approved = Proposals::approveSigned($company, $tradesman, $signed);

    foreach ([$superseded, $replaced, $withdrawn, $approved] as $done) {
        expect($done->ok())->toBeTrue($done->reason ?? '');
    }
    foreach ([$answered, $bySentence, $orphaned, $signature, $repeated, $forged] as $refused) {
        expect($refused->ok())->toBeFalse();
    }
    expect($repeated->rejectionCode(''))->toBe(RaiseProposal::ALREADY_PENDING)
        ->and($orphaned->rejectionCode(''))->toBe('invalid_predecessor');
}

it('po výmazu žádný vstup příkazu ke kartám zákazníka nenese jeho slova; ID a výsledek zůstanou, cizí záznamy taky', function () {
    wordsOnCards($this->company, $this->tradesman, $this->neighbourRoom, 'Sousedovi');
    $foreignTradesman = Proposals::tradesman($this->other);
    wordsOnCards($this->other, $foreignTradesman, Proposals::room($this->other, '+420777000111'), 'Horákové');
    [$neighbours, $foreign] = [cardInvocations($this->company), cardInvocations($this->other)];
    wordsOnCards($this->company, $this->tradesman, $this->room, 'Horákové');
    $before = array_diff_key(cardInvocations($this->company), $neighbours);
    // Každý typ příkazu slova před výmazem opravdu nese, jinak by test nic nehlídal.
    $named = array_filter($before, fn (array $row) => str_contains(json_encode($row['input'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'Horákové'));
    expect(array_values(array_unique(array_column($named, 'type'))))->toEqualCanonicalizing(array_keys(CARD_INPUT_FIELDS));

    ($this->erase)();

    $after = cardInvocations($this->company);
    expect(array_intersect_key($after, $neighbours))->toBe($neighbours)
        ->and(cardInvocations($this->other))->toBe($foreign);
    foreach ($before as $id => $row) {
        $erased = $after[$id];
        // Povedené založení karty má vstup prázdný celý (`clearRecord()`), ostatní příkazy jen pole se slovy.
        $raised = $row['type'] === RaiseProposal::class && $row['outcome'] === 'ok';
        $kept = $raised ? [] : [...$row['input'], ...array_fill_keys(CARD_INPUT_FIELDS[$row['type']], null)];
        expect($erased['input'])->toBe($kept, $row['type'])
            ->and([$erased['outcome'], $erased['reason']])->toBe([$row['outcome'], $row['reason']])
            ->and(array_diff_key($erased['result'], ['payload_hash' => true]))->toBe(array_diff_key($row['result'], ['payload_hash' => true]));
        // Otisk obsahu nástupce by šel ze slov znovu spočítat, ve výsledku nahrazení proto nezůstane.
        if (in_array($row['type'], [SupersedeProposal::class, ReplaceEditedCard::class], true)) {
            expect($erased['result']['payload_hash'] ?? null)->toBeNull()
                ->and(array_keys($erased['result']))->toEqualCanonicalizing(array_keys($row['result']));
        }
    }
});

it('nahrazení karty v rozhovoru řemeslníka se rediguje, když ID vymazaného nese původní, nebo nová karta; jinak ne', function () {
    $third = People::create($this->company, 'Petr Malý', '+420777000333');
    $merge = fn (string $into): RaiseProposal => Proposals::make('approval', ['command' => ['type' => 'merge_persons', 'input' => ['from_person_id' => $third, 'into_person_id' => $into]]], $this->tradesman, subjectType: 'conversation');
    $replace = function (string $from, string $to) use ($merge): string {
        $card = Proposals::id(Proposals::send($this->company, $merge($from)));
        $result = CompanyActions::run($this->company, new ReplaceEditedCard($card, ['reason' => 'edited_on_card', 'facts' => ['item' => 'Koupelna Horákové']], $merge($to)), actor: Actor::assistantFor($this->company->id, $this->tradesman));
        expect($result->ok())->toBeTrue($result->reason ?? '');

        return (string) $result->invocationId;
    };
    $away = $replace($this->person, $this->neighbour);
    $towards = $replace($this->neighbour, $this->person);
    $elsewhere = $replace($this->neighbour, $this->neighbour);
    $kept = cardInvocations($this->company)[$elsewhere];

    ($this->erase)();

    $after = cardInvocations($this->company);
    expect($after[$away]['input'])->toMatchArray(['withdrawal' => null, 'replacement' => null])
        ->and($after[$towards]['input'])->toMatchArray(['withdrawal' => null, 'replacement' => null])
        ->and($after[$elsewhere])->toBe($kept);
});
