<?php

use App\Domain\Actions\Actor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Druhy záznamů rozhovoru jsou moduly v registru: každý říká, kdo ho píše a jaký má obsah
 * a odkazy. Jádro (`AppendEntry`) ověří jen členství a existenci odkazu ve firmě.
 */

beforeEach(function () {
    [$this->company] = Companies::two();
    $this->userId = Proposals::tradesman($this->company);
    $this->assistant = Actor::assistantFor($this->company->id, $this->userId);
});

it('registr zná text řemeslníka, text parťáka, blok, odkaz na návrh, výsledek karty, odkaz na krok, týdenní shrnutí a úkon v aplikaci', function () {
    expect(app(EntryKinds::class)->names())->toBe(['text_user', 'file_user', 'text_assistant', 'block', 'proposal_ref', 'proposal_outcome', 'step_ref', 'learned_week', 'app_action']);
});

it('neplatný obsah nebo odkazy jsou odmítnutí invalid_entry', function (string $kind, array $body, bool $proposal, bool $step) {
    $proposalId = $proposal ? Proposals::question($this->company, Proposals::room($this->company)) : null;
    $stepId = $step ? app(Steps::class)->record(Actor::system($this->company->id), new RecordStep(StepKind::Did), 'step:1')->data['step_id'] : null;

    $result = Conversations::append($this->assistant, $this->userId, $kind, $body, $proposalId, $stepId);

    expect($result->ok())->toBeFalse()->and($result->data['code'] ?? null)->toBe('invalid_entry')
        ->and(Conversations::visible($this->company, $this->userId))->toBe(0);
})->with([
    'text bez textu' => ['text_assistant', [], false, false],
    'prázdný text' => ['text_assistant', ['text' => '  '], false, false],
    'text s polem navíc' => ['text_assistant', ['text' => 'x', 'price' => 100], false, false],
    'text s odkazem na návrh' => ['text_assistant', ['text' => 'x'], true, false],
    'text jako seznam' => ['text_assistant', ['x'], false, false],
    'blok bez druhu' => ['block', [], false, false],
    'blok s druhem mimo tvar' => ['block', ['type' => 'Faktura!', 'slots' => []], false, false],
    'blok neznámého druhu' => ['block', ['type' => 'invoice', 'slots' => []], false, false],
    'blok bez slotů' => ['block', ['type' => 'free_time'], false, false],
    'blok se sloty mimo schéma' => ['block', ['type' => 'free_time', 'slots' => ['from' => '2026-11-05']], false, false],
    'blok s obsahem navíc' => ['block', [...Conversations::block(), 'text' => 'x'], false, false],
    'návrh bez odkazu' => ['proposal_ref', [], false, false],
    'návrh s obsahem' => ['proposal_ref', ['text' => 'x'], true, false],
    'návrh s odkazem na krok' => ['proposal_ref', [], true, true],
    'výsledek karty bez odkazu' => ['proposal_outcome', [], false, false],
    'výsledek karty s obsahem' => ['proposal_outcome', ['text' => 'x'], true, false],
    'krok bez odkazu' => ['step_ref', [], false, false],
    'krok s odkazem na návrh' => ['step_ref', [], true, false],
    'úkon bez události' => ['app_action', [], false, false],
    'úkon s ID mimo tvar' => ['app_action', ['event_id' => 'pes'], false, false],
    'úkon s obsahem navíc' => ['app_action', ['event_id' => (string) Str::uuid7(), 'text' => 'x'], false, false],
    'úkon s odkazem na návrh' => ['app_action', ['event_id' => (string) Str::uuid7()], true, false],
    'shrnutí bez pamětí' => ['learned_week', ['memory_ids' => []], false, false],
    'shrnutí s ID mimo tvar' => ['learned_week', ['memory_ids' => ['pes']], false, false],
    'shrnutí s textem paměti' => ['learned_week', ['memory_ids' => [(string) Str::uuid7()], 'text' => 'Zvonit dvakrát.'], false, false],
]);

it('neznámý druh, neexistující krok a ID mimo tvar jsou odmítnutí, ne chyba', function () {
    expect(Conversations::append($this->assistant, $this->userId, 'voice_note', ['text' => 'x'])->data['code'] ?? null)->toBe('unknown_entry_kind')
        ->and(Conversations::append($this->assistant, $this->userId, 'step_ref', [], stepId: (string) Str::uuid7())->data['code'] ?? null)->toBe('unknown_step')
        ->and(Conversations::append($this->assistant, $this->userId, 'text_assistant', ['text' => 'x'], turnId: 'tah-1')->data['code'] ?? null)->toBe('invalid_entry');
});

it('parťák i systém píší záznamy parťáka a pořadí roste bez mezer', function () {
    $step = app(Steps::class)->record(Actor::system($this->company->id), new RecordStep(StepKind::Did), 'step:1')->data['step_id'];

    $results = [
        Conversations::append(Actor::tradesman($this->company->id, $this->userId), $this->userId, 'text_user', ['text' => 'Co mám dnes?']),
        Conversations::assistantText($this->company, $this->userId),
        Conversations::append(Actor::system($this->company->id), $this->userId, 'step_ref', [], stepId: $step),
        Conversations::append($this->assistant, $this->userId, 'block', Conversations::block()),
    ];

    expect(array_map(fn ($result) => [$result->ok(), $result->data['seq']], $results))->toBe([[true, 1], [true, 2], [true, 3], [true, 4]])
        ->and(Conversations::events($this->company->id))->toHaveCount(4)
        ->and(Conversations::events($this->company->id))->toContainNoPersonalData(['Co mám dnes?', 'Hotovo, fakturu mám připravenou.']);
});

it('ID uživatele velkými písmeny píše do téhož rozhovoru a navazuje v pořadí', function () {
    $upper = Conversations::append(Actor::system($this->company->id), strtoupper($this->userId), 'text_assistant', ['text' => 'Souhrn dne.'], context: $this->userId);
    $lower = Conversations::assistantText($this->company, $this->userId);

    expect([$upper->data['seq'], $lower->data['seq']])->toBe([1, 2])
        ->and(Conversations::events($this->company->id)[0]['payload']['user_id'])->toBe($this->userId)
        ->and(Conversations::visible($this->company, $this->userId))->toBe(2);
});

it('modelu se záznam ukazuje pod tím, kdo ho píše; jinak jen druh, který to sám řekne (úkon v aplikaci)', function () {
    $kinds = app(EntryKinds::class);

    expect(array_map($kinds->shownAuthor(...), array_combine($kinds->names(), $kinds->names())))->toBe([
        'text_user' => 'tradesman', 'file_user' => 'tradesman', 'text_assistant' => 'assistant', 'block' => 'assistant', 'proposal_ref' => 'assistant',
        'proposal_outcome' => 'assistant', 'step_ref' => 'assistant', 'learned_week' => 'assistant', 'app_action' => 'system',
    ])->and(fn () => $kinds->shownAuthor('voice_note'))->toThrow(LogicException::class, 'není registrovaný');
});

it('uložený záznam s druhem bez modulu je chyba nasazení, ne odmítnutí čtenáře', function () {
    expect(fn () => app(EntryKinds::class)->stored('voice_note'))->toThrow(LogicException::class, 'není registrovaný')
        ->and(app(EntryKinds::class)->stored('text_user')->name())->toBe('text_user');
});
