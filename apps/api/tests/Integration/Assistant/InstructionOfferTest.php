<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeRule\Learning\ApprovalProof;
use App\Domain\Assistant\Tools\ProposeRule\Learning\LearningOffer;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Proposals\Types\Question\Contents\Learning\LearningContent;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Návrh dohody po třech stejných pokynech (#433; zakladatel 4. 11. 2026: „trikrat jsi mi rekl, ze mam udelat toto stejne
 * navrhne pravidlo a remeslnik bud potvrdi nebo zrusi“). Šev tahu s fake modelem: důkazem jsou zprávy řemeslníka
 * `instructions/<id>`, které model našel v promptu.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | tři pokyny, Bára nabídne volnou dohodu s jejich adresami | karta `learning`, žádná dohoda; po volbě dohoda s původem `proposal` |
 * | řemeslník dá „Ne“ | nic nevznikne; o tytéž zprávy se měsíc opřít nedá, ani se čtvrtou; tři nové projdou; po měsíci projdou i staré |
 * | méně než tři zprávy, i s `basis` answer nebo s kartou k nim | chyba, nic |
 * | zpráva Báry, kolegy, cizí firmy, neexistující | chyba, nic |
 * | mezi pokyny jeho ťuknutá odpověď na kartě | počítá se |
 * | tři karty a tři pokyny | projde; dvě karty a jeden pokyn ne |
 * | samostatnost s pokyny jako důkazem | chyba, nic (doloží ji jen schválené karty, #264) |
 *
 * Že model pozná „totéž stejně“, měří eval (TODO(#746)).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    TimeTravel::to($this, '2026-11-09 10:00');
    $this->scene = Appointments::scene();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

const INSTRUCTION = 'Účtenku z obchodu vždycky zapiš k zakázce, na které zrovna dělám.';

/** `$count` pokynů řemeslníka, na každý tah s krátkou odpovědí, takže je příští tah má v historii. */
function instructions(Appointments $scene, int $count): void
{
    foreach (range(1, $count) as $ignored) {
        TradesmanTurns::ask($scene, INSTRUCTION, [Reply::withText('Dobře.')]);
        Turns::drainEvents();
    }
}

/**
 * Adresy zpráv řemeslníka, jak je tah modelu dal: z historie a ze vstupu.
 *
 * @return list<string>
 */
function instructionRefs(Prompt $prompt): array
{
    $history = TradesmanTurns::subject($prompt->system)['conversation']['history'] ?? [];
    $inputs = json_decode($prompt->messages[0]->content[0]->text, true, flags: JSON_THROW_ON_ERROR);

    return array_map(fn (string $id) => "instructions/{$id}", [...array_column($history, 'id'), ...array_column($inputs, 'id')]);
}

/**
 * Řemeslník pošle pokyn a Bára nabídne dohodu o adresy, které vybere `$evidence` z těch v promptu; vrátí `[text, chyba]`.
 *
 * @param  Closure(list<string>): list<string>|null  $evidence
 * @param  array<string, mixed>  $input
 * @return array{0: string, 1: bool}
 */
function instructionOffer(Appointments $scene, ?Closure $evidence = null, array $input = []): array
{
    $model = TradesmanTurns::ask($scene, INSTRUCTION, [
        fn (Prompt $prompt) => Reply::withToolCall(ProposeRuleTool::NAME, [
            'kind' => 'free', 'sentence' => INSTRUCTION, 'about_price_or_discount' => false, 'basis' => 'pattern',
            'change' => 'Účtenky budu k zakázce zapisovat rovnou.', 'scopes' => [['scope' => 'company']],
            'evidence' => $evidence === null ? instructionRefs($prompt) : $evidence(instructionRefs($prompt)),
            ...$input,
        ], id: 'call_offer'),
        Reply::withText('Hotovo.'),
    ]);
    [$text, $error] = ReplyTurns::results($model)[0];
    Turns::drainEvents();

    return [explode("\n\nV tomto tahu", $text)[0], $error];
}

/** @return list<string> adresy zpráv, které řemeslník napsal (ne ťuknutí) */
function instructionWritten(Appointments $scene): array
{
    return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => DB::table('conversation_entries')->where('user_id', $scene->workerId)->where('kind', 'text_user')->pluck('id')
        ->map(fn (string $id) => "instructions/{$id}")->all()));
}

/** @return list<object{id: string, status: string, payload: string}> */
function instructionCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->>'kind' = ?", [LearningContent::NAME])->orderBy('created_at')->get()->all());
}

function answerInstructionCard(Appointments $scene, string $option): void
{
    Proposals::answer($scene->company, $scene->workerId, instructionCards($scene)[0]->id, ['option' => $option]);
    Turns::drainEvents();
}

it('po třetím stejném pokynu karta s nabídkou; dohoda vznikne až po potvrzení, s původem proposal', function () {
    instructions($this->scene, 2);

    $result = instructionOffer($this->scene);
    [$card] = instructionCards($this->scene);
    $evidence = json_decode($card->payload, true)['evidence'];

    expect($result)->toBe([LearningOffer::ASKED, false])
        ->and($evidence)->toHaveCount(3)
        ->and(Rules::count($this->scene->company))->toBe(0);

    answerInstructionCard($this->scene, 'company');
    $rule = CompanyContext::run($this->scene->company->id, fn () => (array) DB::table('rule_versions')->sole());

    expect($rule)->toMatchArray(['kind' => 'free', 'origin' => 'proposal', 'origin_ref' => $card->id, 'confirmed_by' => $this->scene->workerId]);
});

it('po „Ne“ se o tytéž pokyny měsíc opřít nedá, ani se čtvrtým; tři nové projdou, staré až po měsíci', function () {
    instructions($this->scene, 2);
    instructionOffer($this->scene);
    $declined = json_decode(instructionCards($this->scene)[0]->payload, true)['evidence'];
    answerInstructionCard($this->scene, LearningContent::DISCARD);
    $card = 'proposals/'.instructionCards($this->scene)[0]->id;

    // Čtvrtý pokyn a dva z odmítnutých.
    $again = instructionOffer($this->scene, fn (array $refs) => [...array_slice($declined, 0, 2), end($refs)]);
    expect($again)->toBe([sprintf(LearningOffer::DECLINED, $card), true])
        ->and(instructionCards($this->scene))->toHaveCount(1)
        ->and(Rules::count($this->scene->company))->toBe(0);

    // Tři pokyny, které v odmítnuté nabídce nebyly.
    instructions($this->scene, 1);
    expect(instructionOffer($this->scene, fn (array $refs) => array_slice(array_values(array_diff($refs, $declined)), -3)))->toBe([LearningOffer::ASKED, false]);

    TimeTravel::to($this, '2026-12-10 10:00');
    foreach ($declined as $ref) {
        BlindFake::knows(Str::after($ref, '/'), 'pokyny z odmítnuté nabídky; po měsíci je Bára znovu najde v historii, test hlídá jen lhůtu');
    }
    // Jiné znění, ať nenarazí na čekající kartu z nových pokynů.
    expect(instructionOffer($this->scene, fn () => $declined, ['change' => 'Účtenky už nebudeš muset zmiňovat.']))->toBe([LearningOffer::ASKED, false]);
});

it('s méně než třemi zprávami nabídka nevznikne, ani jako odpověď', function (string $basis) {
    instructions($this->scene, 1);

    $result = instructionOffer($this->scene, input: ['basis' => $basis]);

    expect($result[1])->toBeTrue()
        ->and($result[0])->toBe(sprintf(LearningOffer::TOO_FEW, ...($basis === 'pattern' ? ['pattern', 3, 2] : ['instructions', 3, 2])))
        ->and(instructionCards($this->scene))->toBe([]);
})->with(['answer', 'pattern']);

it('dva pokyny a jiný záznam k nim tři pokyny nejsou', function () {
    instructions($this->scene, 1);
    $other = 'proposals/'.Str::uuid7();
    BlindFake::knows(Str::after($other, '/'), 'cizí záznam k doplnění počtu, počet se ověří dřív než on');

    $result = instructionOffer($this->scene, fn (array $refs) => [...$refs, $other]);

    expect($result)->toBe([sprintf(LearningOffer::TOO_FEW, 'instructions', 3, 2), true]);
});

it('cizí zpráva pokyn není', function (string $whose) {
    instructions($this->scene, 2);
    $id = (string) Str::uuid7();
    if ($whose !== 'neexistující') {
        $other = $whose === 'cizí firma' ? Appointments::scene(phone: '602111222') : $this->scene;
        $userId = match ($whose) {
            'Bára' => $this->scene->workerId,
            'kolega' => Proposals::tradesman($this->scene->company),
            default => $other->workerId,
        };
        $whose === 'Bára'
            ? Conversations::assistantText($this->scene->company, $userId)
            : Conversations::append(Actor::tradesman($other->company->id, $userId), $userId, 'text_user', ['text' => INSTRUCTION]);
        $id = UserContext::run($userId, fn () => CompanyContext::run($other->company->id, fn () => (string) DB::table('conversation_entries')->where('user_id', $userId)->orderByDesc('seq')->value('id')));
        Turns::drainEvents();
    }
    BlindFake::knows($id, "záznam ({$whose}), který v pokynech řemeslníka není; test hlídá, že ho kód nepustí");

    // Dva jeho pokyny z historie, ten dnešní nahrazuje podstrčená adresa.
    $result = instructionOffer($this->scene, fn (array $refs) => ["instructions/{$id}", ...array_slice(array_values(array_diff($refs, ["instructions/{$id}"])), 0, 2)]);

    expect($result)->toBe([sprintf(LearningOffer::UNKNOWN_EVIDENCE, "instructions/{$id}"), true])
        ->and(instructionCards($this->scene))->toBe([]);
})->with(['Bára', 'kolega', 'cizí firma', 'neexistující']);

it('samostatnost pokyny nedoloží', function () {
    instructions($this->scene, 2);

    $result = instructionOffer($this->scene, input: ['kind' => 'autonomy', 'params' => ['level' => 'do_and_tell', 'area' => 'money'], 'scope' => 'company']);

    expect($result)->toBe([sprintf(ApprovalProof::NOT_PROVEN, 'autonomy', 5), true])
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->count()))->toBe(0)
        ->and(Rules::count($this->scene->company))->toBe(0);
});

it('ťuknutá odpověď na kartě je taky jeho pokyn', function () {
    instructions($this->scene, 2);
    $card = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'text', 'text' => 'Mám účtenku zapsat k zakázce?', 'options' => ['Ano', 'Ne']], $this->scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['option' => 'Ano']);
    Turns::drainEvents();
    $tapped = 'instructions/'.TradesmanTurns::lastOutcome($this->scene);

    // Dva napsané pokyny z historie a ťuknutí; bez něj by byly jen dva.
    $result = instructionOffer($this->scene, fn (array $refs) => [...array_slice(array_values(array_diff($refs, [$tapped])), 0, 2), ...array_intersect($refs, [$tapped])]);

    expect($result)->toBe([LearningOffer::ASKED, false])
        ->and(json_decode(instructionCards($this->scene)[0]->payload, true)['evidence'])->toContain($tapped);
});

it('smíšený důkaz: pokynů musí být tři, i když karet je dost', function (int $cards, int $messages, bool $passes) {
    instructions($this->scene, 2);
    $answered = array_map(function () {
        $card = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'text', 'text' => 'Zapsat účtenku?'], $this->scene->workerId, subjectType: 'conversation'));
        Turns::drainEvents();
        Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['text' => 'Ano, k zakázce.']);
        Turns::drainEvents();
        BlindFake::knows($card, 'vyřízená karta z přípravy testu; test hlídá počty, ne odkud adresu Bára má');

        return "proposals/{$card}";
    }, range(1, $cards));

    // Z promptu jen adresy tří pokynů z tohoto testu, ne ťuknutí z karet.
    $written = fn (array $refs) => array_slice(array_values(array_intersect($refs, instructionWritten($this->scene))), -$messages);
    $result = instructionOffer($this->scene, fn (array $refs) => [...$answered, ...$written($refs)]);

    expect($result)->toBe($passes ? [LearningOffer::ASKED, false] : [sprintf(LearningOffer::TOO_FEW, 'instructions', 3, $messages), true]);
})->with([
    'tři a tři' => [3, 3, true],
    'dvě karty a jeden pokyn' => [2, 1, false],
]);
