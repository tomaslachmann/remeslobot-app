<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Tradesman\ContactQuestions\ContactQuestionBrief;
use App\Domain\Assistant\Tools\AnswerContactQuestion\AnswerContactQuestionTool;
use App\Domain\Company\Company;
use App\Domain\Contacts\Actions\RaiseContactQuestions;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Contacts\Classification\ContactClassifier;
use App\Domain\Contacts\ContactKeys;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Contacts\ContactQuestions;
use Tests\Support\Contacts\ContactsGrant;
use Tests\Support\People;

/*
 * Šev 1 (#1571, příběhy 74 a 45): člověka, kterého má řemeslník v telefonu jako soukromý kontakt a u firmy je zákazník,
 * Bára v rozhovoru s řemeslníkem zmíní jednou: pokyn se zeptat dostane první tah jejího člena, který odpověď zaznamená,
 * další už ne, a jiný člen ji nevidí nikdy (zakladatel 21. 11. 2026: „Jen vlastník čísla“). Odpověď zapíše `answer_contact_question` stejnou akcí
 * jako `PUT /contacts/questions/{person}`: pracovní se pak ukládá, soukromý ne. Bez odpovědi se nic nemění.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    syncContactsOf($this->scene->company, $this->scene->workerId);
    $this->petra = People::create($this->scene->company, 'Petra Malá', '+420602555444');
    markPrivate($this->scene->company, $this->scene->workerId, '+420602555444');
    expect(ContactQuestions::offer($this->scene->company, $this->scene->workerId, $this->petra)->data['asked'])->toBeTrue();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

function syncContactsOf(Company $company, string $user): void
{
    ContactsGrant::give($company->id, $user);
    UserContext::run($user, fn () => app(Actions::class)->run(Actor::tradesman($company->id, $user), new SyncContacts('all', [], [], 0)));
}

function markPrivate(Company $company, string $user, string $number): void
{
    $hash = CompanyContext::run($company->id, fn () => app(ContactKeys::class)->hash($user, $number));
    UserContext::run($user, fn () => app(Actions::class)->run(Actor::tradesman($company->id, $user), new SetContactPrivacy($hash, true)));
}

/** Systémový kontext prvního volání modelu v tahu. */
function questionContext(FakeModel $model): string
{
    return $model->prompts()[0]->system;
}

/** Data za textem `$text` v kontextu prvního volání: lidé otázek, nebo jiný klíč (`null`, když chybí). */
function questionData(FakeModel $model, string $text, string $key = 'contact_questions'): mixed
{
    $line = strtok(explode($text."\n", questionContext($model), 2)[1] ?? '', "\n");

    return json_decode((string) $line, true)[$key] ?? null;
}

/** Tah, ve kterém model zavolá `answer_contact_question`; vrátí výsledek pro model. */
function answerQuestionCall(Appointments $scene, array $input): array
{
    $model = TradesmanTurns::ask($scene, 'Petra je zákaznice, normálně ukládej.', [Reply::withToolCall(AnswerContactQuestionTool::NAME, $input, id: 'call_answer'), Reply::withText('Dobře.')]);
    $result = array_last($model->prompts()[1]->messages)->content[0];

    return ['text' => $result->content, 'error' => $result->isError];
}

it('první tah člena dostane pokyn se zeptat, další jen data bez připomínání a bez odpovědi se nic nezmění', function () {
    $first = TradesmanTurns::ask($this->scene, 'Co mám zítra?', [Reply::withText('Zítra nic.')]);
    $second = TradesmanTurns::ask($this->scene, 'A pozítří?', [Reply::withText('Taky nic.')]);

    expect(questionContext($first))->toContain(ContactQuestionBrief::BRIEF)
        ->and(questionContext($first))->toContain('"person_id":"'.$this->petra.'","name":"Petra Malá"')
        ->and(questionContext($first))->not->toContain(ContactQuestionBrief::ASKED)
        ->and(questionContext($second))->not->toContain(ContactQuestionBrief::BRIEF)
        ->and(questionContext($second))->toContain(ContactQuestionBrief::ASKED."\n".'{"contact_questions":[{"person_id":"'.$this->petra.'","name":"Petra Malá"}]}')
        ->and(ContactQuestions::questions($this->scene->company, $this->scene->workerId))->toBe([['person_id' => $this->petra, 'use_for_work' => null]]);
});

it('kolega otázku člena nedostane a jeho tah ji neoznačí', function () {
    $colleague = Companies::user();
    Companies::addMember($this->scene->company, $colleague);
    $theirs = Appointments::scene($this->scene->company, '777000111', $colleague->id);

    $model = TradesmanTurns::ask($theirs, 'Co mám zítra?', [Reply::withText('Zítra nic.')]);
    $own = TradesmanTurns::ask($this->scene, 'Co mám zítra?', [Reply::withText('Zítra nic.')]);

    expect(questionContext($model))->not->toContain(ContactQuestionBrief::BRIEF)
        ->and(questionContext($model))->not->toContain(ContactQuestionBrief::ASKED)
        ->and(questionContext($own))->toContain(ContactQuestionBrief::BRIEF);
});

it('bez otázky tah nic neoznačuje', function () {
    ContactQuestions::answer($this->scene->company, $this->scene->workerId, $this->petra, true);

    $model = TradesmanTurns::ask($this->scene, 'Co mám zítra?', [Reply::withText('Zítra nic.')]);
    $raises = CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('command_type', RaiseContactQuestions::class)->count());

    expect(questionContext($model))->not->toContain(ContactQuestionBrief::BRIEF)->not->toContain(ContactQuestionBrief::ASKED)->and($raises)->toBe(0);
});

it('odpověď „pracovní“ zapíše otázku a zprávy od člověka se pak ukládají', function () {
    TradesmanTurns::ask($this->scene, 'Co mám zítra?', [Reply::withText('Zítra nic. Petru Malou máš v soukromých, brát ji pracovně?')]);

    $result = answerQuestionCall($this->scene, ['person_id' => "people/{$this->petra}", 'use_for_work' => true]);
    $classified = CompanyContext::run($this->scene->company->id, fn () => app(ContactClassifier::class)->resolve('602555444'));

    expect($result)->toBe(['text' => AnswerContactQuestionTool::WORK, 'error' => false])
        ->and(ContactQuestions::questions($this->scene->company, $this->scene->workerId))->toBe([['person_id' => $this->petra, 'use_for_work' => true]])
        ->and($classified['classification'])->toBe('work');
});

it('odpověď „soukromá“ zapíše otázku a zprávy od člověka se neukládají', function () {
    $result = answerQuestionCall($this->scene, ['person_id' => $this->petra, 'use_for_work' => false]);
    $classified = CompanyContext::run($this->scene->company->id, fn () => app(ContactClassifier::class)->resolve('602555444'));

    expect($result)->toBe(['text' => AnswerContactQuestionTool::PRIVATE, 'error' => false])
        ->and(ContactQuestions::questions($this->scene->company, $this->scene->workerId))->toBe([['person_id' => $this->petra, 'use_for_work' => false]])
        ->and($classified['classification'])->toBe('private');
});

it('člověk bez čekající otázky nic nezapíše a model dostane čekající otázky', function (Closure $person) {
    $id = $person($this->scene);
    BlindFake::knows($id, 'Model pošle člověka mimo otázky; test chyby, ne ID z promptu.');
    $result = answerQuestionCall($this->scene, ['person_id' => $id, 'use_for_work' => true]);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toStartWith('Nic se nezapsalo: ')
        ->and($result['text'])->toEndWith('Čekající otázky: [{"person_id":"'.$this->petra.'","name":"Petra Malá"}]')
        ->and(ContactQuestions::questions($this->scene->company, $this->scene->workerId))->toBe([['person_id' => $this->petra, 'use_for_work' => null]]);
})->with([
    'zákazník bez otázky' => [fn (Appointments $scene) => $scene->customerId],
    'neznámé ID' => [fn () => (string) Str::uuid7()],
]);

it('otázky položí jen jejich řemeslníkovi', function () {
    $colleague = Companies::user();
    Companies::addMember($this->scene->company, $colleague);
    $owner = $this->scene->workerId;

    $result = UserContext::run($owner, fn () => app(Actions::class)->run(Actor::assistantFor($this->scene->company->id, $colleague->id), new RaiseContactQuestions($owner, (string) Str::uuid7(), ContactQuestionBrief::SHOWN)));

    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe('member_only');
});

it('tah, který skončí bez zaznamenané odpovědi, otázku neoznačí a pokyn dostane další tah', function () {
    TradesmanTurns::ask($this->scene, 'Co mám zítra?', [Reply::withText(''), Reply::withText(''), Reply::withText('')]);
    $next = TradesmanTurns::ask($this->scene, 'Co mám zítra?', [Reply::withText('Zítra nic.')]);

    expect(questionContext($next))->toContain(ContactQuestionBrief::BRIEF)->not->toContain(ContactQuestionBrief::ASKED);
});

it('zodpovězená otázka z dalších tahů zmizí', function () {
    TradesmanTurns::ask($this->scene, 'Co mám zítra?', [Reply::withText('Zítra nic. Petru Malou máš v soukromých, brát ji pracovně?')]);
    answerQuestionCall($this->scene, ['person_id' => $this->petra, 'use_for_work' => true]);
    $after = TradesmanTurns::ask($this->scene, 'A pozítří?', [Reply::withText('Taky nic.')]);

    expect(questionContext($after))->not->toContain(ContactQuestionBrief::BRIEF)->not->toContain(ContactQuestionBrief::ASKED);
});

it('druhá odpověď nic nepřepíše a Bára se dozví, že ji řemeslník změní v aplikaci', function () {
    answerQuestionCall($this->scene, ['person_id' => $this->petra, 'use_for_work' => false]);
    $again = answerQuestionCall($this->scene, ['person_id' => $this->petra, 'use_for_work' => true]);

    expect($again)->toBe(['text' => sprintf(AnswerContactQuestionTool::NOT_WRITTEN, 'Otázka už nečeká na odpověď. '.AnswerContactQuestionTool::CHANGE_IN_APP, '[]'), 'error' => true])
        ->and(ContactQuestions::questions($this->scene->company, $this->scene->workerId))->toBe([['person_id' => $this->petra, 'use_for_work' => false]]);
});

it('pokyn i data nesou nejvýš pět lidí a zbytek počtem, zbytek dostane s pokynem další tah', function () {
    foreach (range(1, ContactQuestionBrief::SHOWN) as $i) {
        $person = ContactQuestions::customer($this->scene->company, "+42060255500{$i}", [$this->scene->workerId]);
        ContactQuestions::offer($this->scene->company, $this->scene->workerId, $person);
    }
    $first = TradesmanTurns::ask($this->scene, 'Co mám zítra?', [Reply::withText('Zítra nic.')]);
    $second = TradesmanTurns::ask($this->scene, 'A pozítří?', [Reply::withText('Taky nic.')]);
    $third = TradesmanTurns::ask($this->scene, 'A ve čtvrtek?', [Reply::withText('Taky nic.')]);

    expect(questionData($first, ContactQuestionBrief::BRIEF))->toHaveCount(ContactQuestionBrief::SHOWN)
        ->and(questionData($first, ContactQuestionBrief::BRIEF, 'more_people'))->toBe(1)
        ->and(questionData($second, ContactQuestionBrief::BRIEF))->toHaveCount(1)
        ->and(questionData($second, ContactQuestionBrief::BRIEF, 'more_people'))->toBeNull()
        ->and(questionData($second, ContactQuestionBrief::ASKED))->toBe(questionData($first, ContactQuestionBrief::BRIEF))
        ->and(questionData($third, ContactQuestionBrief::BRIEF))->toBeNull()
        ->and(questionData($third, ContactQuestionBrief::ASKED))->toHaveCount(ContactQuestionBrief::SHOWN)
        ->and(questionData($third, ContactQuestionBrief::ASKED, 'more_people'))->toBe(1);
});
