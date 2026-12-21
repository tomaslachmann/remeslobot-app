<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CancelMistakenAppointment\CancelMistakenAppointmentTool;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\Types\Question\Contents\Learning\LearningContent;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Regresní testy chyby z pokusu P1 (#1823): po ťuknutí na kartu zapsal kód do rozhovoru větu jako zprávu řemeslníka
 * („Schváleno, je to hotové.“, „Nechci to.“) a ta prošla jako jeho slova. Od #1828 se věta za něj nepíše: vyřízení
 * zapíše výsledek od systému, který spouští tah, ale za jeho slova (`cancel_appointment`, `cancel_mistaken_appointment`, …)
 * ani za jeho výrok pro zákazníka (`tradesman_said`) neplatí. Co do karty sám napsal (odpověď vlastními slovy), je jeho zpráva.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | po ťuknutí Schválit / Zamítnout `cancel_appointment` / `cancel_mistaken_appointment` se `said` z odpovědi karty | „tohle v jeho zprávě není“, termín platí |
 * | `tradesman_said` opřený o výsledek karty od systému | bez opory |
 * | vlastní slova napsaná do karty | jeho slova i výrok, termín se zruší |
 * | neprovedené schválení, ťuknutí na nabídnuté stažení | stejně jako schválení a zamítnutí |
 * | ťuknutá možnost („Ano“) | jeho odpověď i s otázkou (výsledek od systému s jeho slovy a `id`, i `said` u akce) |
 * | ťuknutí na kartě učení (uložený je kód možnosti, karta říká popisek) | výsledek od systému, bez opory |
 * | ťuknutí Schválit / Zamítnout | výsledek od systému ve vstupu tahu bez textu, odpověď ve výtahu výsledku |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    Proposals::registerTestModules();
    TradesmanTurns::install();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->agreedId = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();
    notWordsDrain();
    BlindFake::knows($this->agreedId, 'termín z přípravy testu');
});

function notWordsDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/**
 * Karta s testovacím příkazem ze skutečného doběhlého tahu nad jeho rozhovorem, vyřízená cestou `$how`: ťuknutí
 * `approve` / `decline`, schválení s příkazem, který neprojde (`failed`), nebo ťuknutí na nabídnuté stažení (`withdrawn`).
 */
function notWordsTappedCard(Appointments $scene, string $how): string
{
    TradesmanTurns::ask($scene, 'Pošli Novákovi potvrzení.', [Reply::withText('Dám ti to ke schválení.')]);
    notWordsDrain();
    $turn = collect(Turns::all($scene->company))->last()->id;
    $input = $how === 'failed' ? ['fail' => true] : [];
    $card = Proposals::id(Proposals::send($scene->company, Proposals::make('approval', ['text' => 'Poslat Novákovi potvrzení?', 'command' => ['type' => 'test_command', 'input' => $input]], Proposals::room($scene->company), subjectType: 'room', turnId: $turn)));
    notWordsDrain();
    if ($how === 'withdrawn') {
        test()->travel(25)->hours();
        Proposals::followUp();
        expect(app(DomainProposals::class)->confirmCancel(Actor::tradesman($scene->company->id, $scene->workerId), $card, (string) Str::uuid7())->ok())->toBeTrue();
    } else {
        Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => $how === 'failed' ? 'approve' : $how]);
    }
    notWordsDrain();

    return $card;
}

/**
 * Tah, který po vyřízení karty vznikne, zavolá `$tool` se vstupem `$input`. Vrátí výsledek nástroje, příznak chyby a model.
 *
 * @param  array<string, mixed>  $input
 * @return array{0: string, 1: bool, 2: FakeModel}
 */
function notWordsTurn(Appointments $scene, string $tool, array $input): array
{
    $model = FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_not_words'), Reply::withText('Dobře.')]);
    TradesmanTurns::run($scene);
    [[$result, $error]] = ReplyTurns::results($model);
    notWordsDrain();

    return [explode("\n\n", $result)[0], $error, $model];
}

function notWordsState(Appointments $scene, string $id): AppointmentState
{
    return $scene->load($id)->state;
}

it('ťuknutí zapíše výsledek od systému, ne větu za něj: vstup tahu bez textu, odpověď ve výtahu výsledku (#1828)', function (string $decision, string $answer) {
    notWordsTappedCard($this->scene, $decision);

    $model = FakeModel::swap([Reply::withText('Dobře.')]);
    TradesmanTurns::run($this->scene);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    expect(array_slice(TradesmanTurns::entries($this->scene), -3))->toEqual([['proposal_ref', []], ['proposal_outcome', ['starts_turn' => true]], ['text_assistant', ['text' => 'Dobře.']]])
        ->and($inputs)->toHaveCount(1)
        ->and($inputs[0]['body'])->toBe('')
        ->and($inputs[0]['outcome']['answer'] ?? null)->toBe($answer)
        ->and($inputs[0])->not->toHaveKey('id');
})->with([
    'schválení' => ['approve', 'Schváleno, je to hotové.'],
    'zamítnutí' => ['decline', 'Nechci to.'],
    'neprovedené schválení' => ['failed', 'Schváleno, ale nešlo to: Testovací příkaz odmítnut.'],
    'stažení kartou' => ['withdrawn', 'Zrušeno, už to nechci.'],
]);

it('po ťuknutí se věta od kódu jako jeho slova nepoužije: termín se nezruší (oprava P1)', function (string $decision, string $tool, string $said) {
    notWordsTappedCard($this->scene, $decision);

    [$result, $error] = notWordsTurn($this->scene, $tool, [
        'said' => $said, 'appointment_id' => $this->agreedId,
        ...($tool === CancelAppointmentTool::NAME ? ['text' => 'Dobrý den, {time:1} to bohužel nestihnu.', 'claims' => TradesmanTurns::saidClaims($this->scene)] : []),
    ]);

    expect([$result, $error])->toBe([HisWordsInTurn::NOT_HIS_WORDS, true])
        ->and(notWordsState($this->scene, $this->agreedId))->toBe(AppointmentState::Agreed);
})->with([
    'schválení, zrušení se zprávou' => ['approve', CancelAppointmentTool::NAME, 'Schváleno'],
    'schválení, zapsáno omylem' => ['approve', CancelMistakenAppointmentTool::NAME, 'Schváleno'],
    'zamítnutí, zrušení se zprávou' => ['decline', CancelAppointmentTool::NAME, 'Nechci to'],
    'zamítnutí, zapsáno omylem' => ['decline', CancelMistakenAppointmentTool::NAME, 'Nechci to'],
    'neprovedené schválení, zapsáno omylem' => ['failed', CancelMistakenAppointmentTool::NAME, 'nešlo to'],
    'stažení kartou, zrušení se zprávou' => ['withdrawn', CancelAppointmentTool::NAME, 'už to nechci'],
]);

/** Opora tvrzení `tradesman_said` o záznam s odpovědí na kartu `$card` v rozhovoru scény: jeho zprávu, nebo výsledek od systému. */
function notWordsSupport(Appointments $scene, string $card): ?array
{
    return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, function () use ($card) {
        $entry = ConversationEntry::query()->whereIn('kind', ['text_user', 'proposal_outcome'])->where('proposal_id', $card)->sole();

        $support = app(ClaimKinds::class)->onSide(TradesmanSaidClaim::NAME, tradesman: true)
            ?->support(['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => $entry->id], new ScriptContent([], [], [], [], []));

        // Čas jeho slov hlídá `AppointmentTimeGroundingTest`; tady jde o slova a otázku.
        return $support === null ? null : array_diff_key($support, ['at' => true]);
    }));
}

it('výsledek karty od systému není výrok řemeslníka: tvrzení tradesman_said se o něj neopře (oprava P1)', function (string $decision) {
    $card = notWordsTappedCard($this->scene, $decision);

    expect(notWordsSupport($this->scene, $card))->toBeNull();
})->with(['schválení' => 'approve', 'zamítnutí' => 'decline', 'neprovedené schválení' => 'failed', 'stažení kartou' => 'withdrawn']);

it('ťuknutí na kartě učení zapíše výsledek od systému, ne jeho výrok', function () {
    $card = Proposals::id(Proposals::raise($this->scene->company, 'question', [
        'kind' => LearningContent::NAME, 'change' => 'Příště zákazníkům řeknu, že maluješ jen po svých podlahách.', 'rule_kind' => 'free',
        'sentence' => 'Malování neděláme, jen podlahy.', 'scopes' => [['scope_type' => 'company', 'label' => 'celá firma']],
        'evidence' => ['proposals/0193a0f2-0000-7000-8000-000000000001'],
    ], $this->scene->workerId, subjectType: 'conversation'));
    notWordsDrain();
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['option' => LearningContent::DISCARD]);
    notWordsDrain();

    expect(notWordsSupport($this->scene, $card))->toBeNull();
});

/** Otázka v jeho rozhovoru s možnostmi `$options`, na kterou odpoví `$answer`; vrátí ID karty. */
function notWordsAnsweredQuestion(Appointments $scene, array $answer, array $options = ['nechat']): string
{
    $card = Proposals::id(Proposals::raise($scene->company, 'question', ['kind' => 'text', 'text' => 'Co s tím čtvrtečním termínem?', 'options' => $options], $scene->workerId, subjectType: 'conversation'));
    notWordsDrain();
    Proposals::answer($scene->company, $scene->workerId, $card, $answer);
    notWordsDrain();

    return $card;
}

it('vlastní slova napsaná do karty jsou jeho výrok i s otázkou, na kterou odpověděl', function () {
    $typed = notWordsAnsweredQuestion($this->scene, ['text' => 'Ten čtvrteční jsem zapsal omylem, zruš ho.']);

    expect(notWordsSupport($this->scene, $typed))->toBe(['said' => 'Ten čtvrteční jsem zapsal omylem, zruš ho.', 'question' => 'Co s tím čtvrtečním termínem?']);
});

it('odpověď na kartu nese otázku karty, i když těsně před kartou položila Bára jinou otázku textem (karta má přednost, #2064)', function () {
    Conversations::append(Actor::system($this->scene->company->id), $this->scene->workerId, 'text_assistant', ['text' => 'Mám ten termín přesunout na pátek?']);
    $typed = notWordsAnsweredQuestion($this->scene, ['text' => 'Ano.']);

    expect(notWordsSupport($this->scene, $typed))->toBe(['said' => 'Ano.', 'question' => 'Co s tím čtvrtečním termínem?']);
});

it('slova, která do karty sám napsal, jako jeho slova projdou: termín zapsaný mimo aplikaci se zruší', function () {
    $outside = Appointments::id(CompanyActions::run($this->scene->company, new RecordAgreedAppointment($this->scene->jobId, AppointmentKind::Survey, [Appointments::slot('2026-11-12 12:00')]), 'test:not-words-outside', $this->scene->tradesman()));
    HoldTurns::consumers();
    notWordsDrain();
    BlindFake::knows($outside, 'termín zapsaný mimo aplikaci z přípravy testu');
    notWordsAnsweredQuestion($this->scene, ['text' => 'Ten čtvrteční jsem zapsal omylem, zruš ho.']);

    [$result, $error] = notWordsTurn($this->scene, CancelMistakenAppointmentTool::NAME, ['said' => 'zapsal omylem', 'appointment_id' => $outside]);

    expect($error)->toBeFalse()
        ->and($result)->toStartWith(explode('%s', CancelMistakenAppointmentTool::DONE['cancelled'])[0])
        ->and(notWordsState($this->scene, $outside))->toBe(AppointmentState::Cancelled);
});

it('ťuknutá možnost je jeho odpověď i s otázkou: výsledek od systému nese jeho slova a id (ADR 0049 zásada 9, #1828)', function () {
    $card = notWordsAnsweredQuestion($this->scene, ['option' => 'Ano, zrušit'], ['Ano, zrušit', 'Ne']);

    $model = FakeModel::swap([Reply::withText('Dobře.')]);
    TradesmanTurns::run($this->scene);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    expect(notWordsSupport($this->scene, $card))->toBe(['said' => 'Ano, zrušit', 'question' => 'Co s tím čtvrtečním termínem?'])
        ->and($inputs)->toHaveCount(1)
        ->and($inputs[0]['body'])->toBe('Ano, zrušit')
        ->and($inputs[0])->toHaveKey('id')
        ->and(array_slice(TradesmanTurns::entries($this->scene), -2, 1))->toEqual([['proposal_outcome', ['starts_turn' => true]]]);
});

it('ťuknutá možnost platí jako jeho slova i u akce: termín zapsaný mimo aplikaci se zruší', function () {
    $outside = Appointments::id(CompanyActions::run($this->scene->company, new RecordAgreedAppointment($this->scene->jobId, AppointmentKind::Survey, [Appointments::slot('2026-11-12 12:00')]), 'test:not-words-tapped', $this->scene->tradesman()));
    HoldTurns::consumers();
    notWordsDrain();
    BlindFake::knows($outside, 'termín zapsaný mimo aplikaci z přípravy testu');
    notWordsAnsweredQuestion($this->scene, ['option' => 'Ano, zrušit'], ['Ano, zrušit', 'Ne']);

    [$result, $error] = notWordsTurn($this->scene, CancelMistakenAppointmentTool::NAME, ['said' => 'Ano, zrušit', 'appointment_id' => $outside]);

    expect($error)->toBeFalse()
        ->and($result)->toStartWith(explode('%s', CancelMistakenAppointmentTool::DONE['cancelled'])[0])
        ->and(notWordsState($this->scene, $outside))->toBe(AppointmentState::Cancelled);
});
