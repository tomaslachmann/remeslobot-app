<?php

use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\Contents\Learning\LearningContent;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Karta `learning` (#1214, kritéria 9–12 v komentáři #1214, návrh #1207 §2.4–2.6): nabídka z pozorování s větou, co
 * se změní, volbou rozsahu, „Ne“ a důkazem. Po volbě rozsahu karta provede potvrzení dohody s původem `proposal`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | karta s rozsahy firma a člověk | možnosti `company`, `person`, `discard`; znění „… Mám si to pamatovat pro příště?“ |
 * | řemeslník vybere člověka | dohoda pro něj, původ `proposal`, odkaz na kartu, potvrdil on |
 * | karta s nahrazením | znění řekne, kterou dohodu nahradí; po volbě firmy nová verze nahradí platnou |
 * | „Ne“ nebo vlastní slova | nic nevznikne, odpověď zůstane v záznamu karty |
 * | odpověď jako zpráva řemeslníka | popisek rozsahu, „Ne“, vlastní slova; nikdy kód možnosti |
 * | rozsah dvakrát, rozsah bez popisku, nahrazení bez ID nebo věty nahrazované dohody, s prázdnými nebo s ID, které není text | karta nevznikne (`invalid_payload`) |
 * | karta schválení dohody s původem ze vstupu jiným než `proposal` | návrh nevznikne (`invalid_payload`) |
 *
 * Kdo kartu položí (`propose_rule` s důkazem), testuje LearningProposalTest.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

const LEARNING_CHANGE = 'Příště zákazníkům řeknu, že maluješ jen po svých podlahách.';

/** Karta `learning` s rozsahy firma a zákazník scény, přebitá `$payload`. */
function learningCard(Appointments $scene, array $payload = []): array
{
    return [
        'kind' => LearningContent::NAME, 'change' => LEARNING_CHANGE, 'rule_kind' => 'free', 'sentence' => 'Malování neděláme, jen podlahy.',
        'scopes' => [['scope_type' => 'company', 'label' => 'celá firma'], ['scope_type' => 'person', 'scope_id' => $scene->customerId, 'label' => 'Jan Novák']],
        'evidence' => ['proposals/0193a0f2-0000-7000-8000-000000000001'],
        ...$payload,
    ];
}

/** Položí kartu do rozhovoru řemeslníka scény; vrátí výsledek akce. */
function learningRaise(Appointments $scene, array $payload): Result
{
    return Proposals::raise($scene->company, 'question', $payload, $scene->workerId, subjectType: 'conversation');
}

it('karta nabízí rozsahy a „Ne“ a ptá se větou, co se změní', function () {
    $content = app(QuestionContents::class)->of(learningCard($this->scene), 'invalid_payload');

    expect($content->options(learningCard($this->scene)))->toBe(['company', 'person', LearningContent::DISCARD])
        ->and($content->spokenQuestion(learningCard($this->scene)))->toBe(LEARNING_CHANGE.' Mám si to pamatovat pro příště?');
});

it('po volbě rozsahu vznikne dohoda na něm s původem proposal a odkazem na kartu, potvrdil ji řemeslník', function () {
    $card = Proposals::id(learningRaise($this->scene, learningCard($this->scene)));
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['option' => 'person']);
    Turns::drainEvents();
    $rule = CompanyContext::run($this->scene->company->id, fn () => (array) DB::table('rule_versions')->sole());

    expect($rule)->toMatchArray([
        'kind' => 'free', 'scope_type' => 'person', 'scope_id' => $this->scene->customerId, 'canonical_sentence' => 'Malování neděláme, jen podlahy.',
        'origin' => 'proposal', 'origin_ref' => $card, 'confirmed_by' => $this->scene->workerId,
    ]);
});

it('karta s nahrazením řekne, kterou dohodu nahradí, a po volbě rozsahu ji nahradí', function () {
    $old = Rules::id(Rules::agree($this->scene->company, 'tone', 'company', null, 'Zákazníkům tykej.'));
    $payload = learningCard($this->scene, ['rule_kind' => 'tone', 'sentence' => 'Zákazníkům vykej.', 'replaces' => ['rule_id' => $old, 'sentence' => 'Zákazníkům tykej.']]);
    $card = Proposals::id(learningRaise($this->scene, $payload));
    $spoken = app(QuestionContents::class)->of($payload, 'invalid_payload')->spokenQuestion($payload);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['option' => 'company']);
    Turns::drainEvents();

    expect($spoken)->toBe(LEARNING_CHANGE.' Nahradí dohodu „Zákazníkům tykej.“ Mám si to pamatovat pro příště?')
        ->and(Rules::version($this->scene->company, $old)->valid_until)->not->toBeNull()
        ->and(Rules::inEffect($this->scene->company, 'tone', Rules::customer($this->scene->customerId))?->sentence)->toBe('Zákazníkům vykej.');
});

it('„Ne“ ani odpověď vlastními slovy nic nezapíše a odpověď zůstane na kartě', function (array $answer) {
    $card = Proposals::id(learningRaise($this->scene, learningCard($this->scene)));
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, $answer);
    Turns::drainEvents();
    $stored = Proposals::load($this->scene->company, $card);

    expect(Rules::count($this->scene->company))->toBe(0)
        ->and($stored->status->value)->toBe('answered')
        ->and($stored->answer)->toMatchArray($answer);
})->with([
    'Ne' => [['option' => LearningContent::DISCARD]],
    'vlastní slova' => [['text' => 'Malování dělá kolega, posílej je na něj.']],
]);

it('odpověď do rozhovoru řekne popisek volby, ne její kód', function (array $answer, string $words) {
    $card = Proposals::id(learningRaise($this->scene, learningCard($this->scene)));
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, $answer);
    $proposal = Proposals::load($this->scene->company, $card);

    expect(CompanyContext::run($this->scene->company->id, fn () => app(ProposalTypes::class)->get('question')->spokenAnswer($proposal)))->toBe($words);
})->with([
    'rozsah člověka' => [['option' => 'person'], 'Jan Novák'],
    'firma' => [['option' => 'company'], 'celá firma'],
    'Ne' => [['option' => LearningContent::DISCARD], 'Ne'],
    'vlastní slova' => [['text' => 'Jen u Nováka.'], 'Jen u Nováka.'],
]);

it('karta s rozsahem dvakrát, bez popisku nebo s nahrazením bez věty nahrazované dohody nevznikne', function (array $payload) {
    expect(learningRaise($this->scene, learningCard($this->scene, $payload))->rejectionCode(''))->toBe('invalid_payload');
})->with([
    'rozsah dvakrát' => [['scopes' => [['scope_type' => 'company', 'label' => 'celá firma'], ['scope_type' => 'company', 'label' => 'firma']]]],
    'bez popisku' => [['scopes' => [['scope_type' => 'company', 'label' => ' ']]]],
    'rozsah navíc pole' => [['scopes' => [['scope_type' => 'company', 'label' => 'celá firma', 'kind' => 'tone']]]],
    'nahrazení bez věty' => [['replaces' => ['rule_id' => '0193a0f2-0000-7000-8000-000000000000']]],
    'nahrazení bez ID' => [['replaces' => ['sentence' => 'Zákazníkům tykej.']]],
    'nahrazení s prázdným ID' => [['replaces' => ['rule_id' => ' ', 'sentence' => 'Zákazníkům tykej.']]],
    'nahrazení s prázdnou větou' => [['replaces' => ['rule_id' => '0193a0f2-0000-7000-8000-000000000000', 'sentence' => ' ']]],
    'nahrazení s ID, které není text' => [['replaces' => ['rule_id' => 5, 'sentence' => 'Zákazníkům tykej.']]],
    'nahrazení s polem navíc' => [['replaces' => ['rule_id' => '0193a0f2-0000-7000-8000-000000000000', 'sentence' => 'Zákazníkům tykej.', 'scope' => 'company']]],
]);

it('ze vstupu příkazu dohody jde jen původ proposal', function (string $origin, string $code) {
    $command = ['type' => AgreeRuleCommand::NAME, 'input' => ['kind' => 'free', 'scope_type' => 'company', 'sentence' => 'Malování neděláme.', 'origin' => $origin]];
    $result = Proposals::raise($this->scene->company, 'approval', ['command' => $command], $this->scene->workerId, subjectType: 'conversation');

    expect($result->rejectionCode(''))->toBe($code);
})->with([
    'z návrhu' => ['proposal', ''],
    'šablona' => ['template', 'invalid_payload'],
    'věta' => ['sentence', 'invalid_payload'],
]);
