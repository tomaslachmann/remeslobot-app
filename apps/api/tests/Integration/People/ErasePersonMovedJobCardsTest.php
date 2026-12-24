<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\DeleteQuoteDraft;
use App\Domain\Quotes\Actions\EditQuote;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Quotes;

/*
 * Šev 1 (#1570, zakladatel 23. 12. 2026: „Ano, v samostatném dílu (Doporučeno)“): karty nad zakázkou, která před výmazem
 * přešla na jiného zákazníka (`ChangeJobCustomer`).
 *
 * | Karta | Po výmazu původního zákazníka |
 * |---|---|
 * | nad zakázkou nebo s jejím ID či ID její nabídky, založená, dokud byla jeho | bez textu, čekající stažená |
 * | táž karta založená před ním nebo až po přepsání | beze změny |
 * | karta nad konceptem nabídky, který výmaz smazal, protože má položky z jeho doby, i karta předchozího a dalšího zákazníka | bez textu |
 * | karta z jeho doby nad konceptem, který smazal řemeslník; pozdější karta nového zákazníka nad ním | bez textu; beze změny |
 * | nad termínem a připomínka záznamu Zápisníku z jeho doby, i když připomínka odešla až po přepsání | bez textu |
 * | odmítnuté založení karty nad zakázkou z jeho doby | obsah `null` |
 * | stažená nebo schválená a neprovedená karta z jeho doby | nebudí Báru nad zakázkou a ve složce není |
 * | karta, kterou řemeslník stáhl sám | budí dál a ve složce je |
 * | jiná firma | beze změny |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    [$this->company, $this->other] = Companies::two();
    $this->tradesman = Proposals::tradesman($this->company);
    $this->erased = People::create($this->company, 'Jana Horáková', '+420777000111');
    $this->next = People::create($this->company, 'Petr Malý', '+420777000333');

    $this->ok = function (Action $action): array {
        $result = CompanyActions::run($this->company, $action, actor: Actor::tradesman($this->company->id, $this->tradesman));
        expect($result->ok())->toBeTrue($action::class.': '.($result->reason ?? ''));

        return $result->data;
    };
    $this->move = fn (string $job, string $customer) => ($this->ok)(new ChangeJobCustomer($job, $customer, Jobs::load($this->company, $job)->version));
    $this->erase = fn (string $person) => ($this->ok)(new ErasePerson($person));
    $this->notice = fn (string $text, string $subjectId, string $subjectType = 'job', array $payload = []): string => Proposals::id(Proposals::raise($this->company, 'notice', ['text' => $text, ...$payload], $subjectId, subjectType: $subjectType));
    $this->inTalk = fn (string $text, array $payload): string => ($this->notice)($text, $this->tradesman, 'conversation', $payload);
    // Kartu nabídky v rozhovoru řemeslníka pozná krok jen podle `quote_id` v obsahu.
    $this->quoteCard = function (string $text, string $quote): string {
        $id = ($this->inTalk)($text, []);
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $id)->update(['payload' => json_encode(['text' => $text, 'quote_id' => $quote])]);

        return $id;
    };
    $this->state = function (string $id): array {
        $card = Proposals::load($this->company, $id);

        return [$card->payload['text'], $card->status, $card->erased_at !== null];
    };
    $this->gone = ['', ProposalStatus::Withdrawn, true];
    $this->kept = fn (string $text): array => [$text, ProposalStatus::Pending, false];
});

it('karty nad přepsanou zakázkou z doby vymazaného se stáhnou a přijdou o text, karty jiného zákazníka zůstanou', function () {
    $job = Jobs::create($this->company, $this->next);
    $earlier = [($this->notice)('Malý chce plot.', $job), ($this->inTalk)('Poptávka: Malý.', ['job_id' => $job])];
    ($this->move)($job, $this->erased);
    $hers = [($this->notice)('Horáková chce slevu.', $job), ($this->inTalk)('Poptávka: Horáková.', ['job_id' => $job])];
    ($this->move)($job, $this->next);
    $later = [($this->notice)('Malý volal.', $job), ($this->inTalk)('Poptávka: Malý znovu.', ['job_id' => $job])];
    $unrelated = ($this->notice)('Malý chce vrata.', Jobs::create($this->company, $this->next));
    $foreignJob = Jobs::create($this->other, People::create($this->other, 'Jana Horáková', '+420777000111'));
    $foreign = Proposals::id(Proposals::raise($this->other, 'notice', ['text' => 'Horáková chce slevu.'], $foreignJob, subjectType: 'job'));

    ($this->erase)($this->erased);

    expect(array_map($this->state, $hers))->toBe([$this->gone, $this->gone])
        ->and(array_map($this->state, $earlier))->toBe([($this->kept)('Malý chce plot.'), ($this->kept)('Poptávka: Malý.')])
        ->and(array_map($this->state, $later))->toBe([($this->kept)('Malý volal.'), ($this->kept)('Poptávka: Malý znovu.')])
        ->and(($this->state)($unrelated))->toBe(($this->kept)('Malý chce vrata.'))
        ->and(Proposals::load($this->other, $foreign)->payload['text'])->toBe('Horáková chce slevu.');
});

it('karta s ID konceptu nabídky, který přešel se zakázkou a nový zákazník ho má přepsaný, přijde o text jen z doby vymazaného', function () {
    $job = Jobs::create($this->company, $this->erased);
    $quote = (string) ($this->ok)(new CreateQuote($job, Quotes::content()))['quote_id'];
    $hers = ($this->quoteCard)('Poslat nabídku Horákové?', $quote);
    ($this->move)($job, $this->next);
    // Nepřepsaný koncept by výmaz smazal i s pozdějšími kartami (#1569, `ErasePersonProposalReferencesTest`).
    ($this->ok)(new EditQuote($quote, 1, Quotes::content('Pokládka u Malého')));
    $later = ($this->quoteCard)('Poslat nabídku Malému?', $quote);

    ($this->erase)($this->erased);

    expect(($this->state)($hers))->toBe($this->gone)
        ->and(($this->state)($later))->toBe(($this->kept)('Poslat nabídku Malému?'));
});

it('karty nad konceptem, který vznikl před vymazaným a upravil se pro něj, přijdou o text všechny, protože koncept výmaz smazal', function () {
    $job = Jobs::create($this->company, $this->next);
    $quote = (string) ($this->ok)(new CreateQuote($job, Quotes::content()))['quote_id'];
    $cards = [($this->quoteCard)('Poslat nabídku Malému?', $quote)];
    ($this->move)($job, $this->erased);
    ($this->ok)(new EditQuote($quote, 1, Quotes::content('Pokládka u Horákové')));
    $cards[] = ($this->quoteCard)('Poslat nabídku Horákové?', $quote);
    ($this->move)($job, $this->next);
    $cards[] = ($this->quoteCard)('Poslat nabídku Malému znovu?', $quote);

    ($this->erase)($this->erased);

    expect(array_map($this->state, $cards))->toBe([$this->gone, $this->gone, $this->gone])
        ->and(CompanyActions::count($this->company, 'quotes'))->toBe(0);
});

it('koncept, který po přepsání upravil a smazal řemeslník: zmizí text jen kartě z doby vymazaného', function () {
    $job = Jobs::create($this->company, $this->erased);
    $quote = (string) ($this->ok)(new CreateQuote($job, Quotes::content()))['quote_id'];
    $hers = ($this->quoteCard)('Poslat nabídku Horákové?', $quote);
    ($this->move)($job, $this->next);
    ($this->ok)(new EditQuote($quote, 1, Quotes::content('Pokládka u Malého')));
    $later = ($this->quoteCard)('Poslat nabídku Malému?', $quote);
    ($this->ok)(new DeleteQuoteDraft($quote, Quotes::load($this->company, $quote)->version));

    ($this->erase)($this->erased);

    expect(($this->state)($hers))->toBe($this->gone)
        ->and(($this->state)($later))->toBe(($this->kept)('Poslat nabídku Malému?'));
});

it('připomínka záznamu Zápisníku z doby vymazaného přijde o text, i když odešla až po přepsání zakázky', function () {
    $job = Jobs::create($this->company, $this->erased);
    $entry = fn (string $text): string => (string) ($this->ok)(new AddNotebookEntry('Nákup', $text, null, null, $job, 'conversation'))['entry_id'];
    $hers = $entry('zavolat Horákové');
    ($this->move)($job, $this->next);
    $reminder = ($this->notice)('Připomínka: zavolat Horákové', $hers, 'notebook_entry');
    $later = ($this->notice)('Připomínka: zavolat Malému', $entry('zavolat Malému'), 'notebook_entry');

    ($this->erase)($this->erased);

    expect(($this->state)($reminder))->toBe($this->gone)
        ->and(($this->state)($later))->toBe(($this->kept)('Připomínka: zavolat Malému'));
});

it('karta nad uvolněným termínem z doby vymazaného přijde o text, karta nad termínem nového zákazníka ne', function () {
    $scene = Appointments::scene($this->company, '777000444');
    $hold = fn (string $at): string => $scene->held($scene->tradesman(), Appointments::slot($at));
    $hers = $hold('2027-03-01 09:00');
    Appointments::ok($scene->release($scene->tradesman(), $hers));
    ($this->move)($scene->jobId, $this->next);
    $card = ($this->notice)('Termín Novákové je uvolněný.', $hers, 'appointment');
    $later = ($this->notice)('Termín pro Malého čeká.', $hold('2027-03-02 09:00'), 'appointment');

    ($this->erase)($scene->customerId);

    expect(($this->state)($card))->toBe($this->gone)
        ->and(($this->state)($later))->toBe(($this->kept)('Termín pro Malého čeká.'));
});

it('odmítnuté založení karty nad přepsanou zakázkou přijde o obsah, jen když je z doby vymazaného', function () {
    $job = Jobs::create($this->company, $this->erased);
    $refuse = fn (string $text) => expect(Proposals::raise($this->company, 'notice', ['text' => $text, 'neznámé' => 1], $job, subjectType: 'job')->ok())->toBeFalse();
    $refuse('Horáková chce slevu.');
    ($this->move)($job, $this->next);
    $refuse('Malý chce slevu.');

    ($this->erase)($this->erased);

    $payloads = DB::connection(Connections::OWNER)->table('action_invocations')->where('command_type', RaiseProposal::class)->orderBy('id')
        ->pluck('input')->map(fn (string $input) => json_decode($input, true)['payload'])->all();
    expect($payloads)->toBe([null, ['text' => 'Malý chce slevu.', 'neznámé' => 1]]);
});

it('výmaz nového zákazníka vyprázdní všechny karty jeho zakázky, i z doby původního', function () {
    $job = Jobs::create($this->company, $this->erased);
    $earlier = ($this->notice)('Horáková chce slevu.', $job);
    ($this->move)($job, $this->next);
    $his = ($this->notice)('Malý volal.', $job);

    ($this->erase)($this->next);

    expect(array_map($this->state, [$earlier, $his]))->toBe([$this->gone, $this->gone]);
});

it('karta z doby vymazaného po výmazu nebudí Báru nad zakázkou nového zákazníka a ve složce není; kartu, kterou stáhl řemeslník sám, to nemění', function () {
    Queue::fake();
    $job = Jobs::create($this->company, $this->erased);
    $approval = fn (string $text): string => Proposals::id(Proposals::raise($this->company, 'approval', ['text' => $text, 'command' => ['type' => 'test_command', 'input' => []]], $job, subjectType: 'job'));
    $pending = $approval('Poslat Horákové slevu?');
    $approved = $approval('Poslat Horákové vzorník?');
    ($this->move)($job, $this->next);
    $later = $approval('Poslat Malému vzorník?');
    Turns::drainEvents();
    expect(Proposals::answer($this->company, $this->tradesman, $approved, ['decision' => 'approve'])->ok())->toBeTrue();

    ($this->erase)($this->erased);
    Turns::drainEvents();

    $inDossier = fn (): array => array_column(Dossiers::of($this->company, CueSubject::JOB, $job)['settled_cards'] ?? [], 'id');
    expect(array_map(fn (string $id) => Proposals::load($this->company, $id)->outcome, [$pending, $approved]))->toBe([SettlementOutcome::Withdrawn, SettlementOutcome::Failed])
        ->and(Proposals::settledCue($this->company, $pending))->toBeNull()
        ->and(Proposals::settledCue($this->company, $approved))->toBeNull()
        ->and($inDossier())->toBe([]);

    $this->travel(25)->hours();
    Proposals::followUp();
    expect(app(DomainProposals::class)->confirmCancel(Actor::tradesman($this->company->id, $this->tradesman), $later, (string) Str::uuid7())->ok())->toBeTrue();
    Turns::drainEvents();

    expect(Proposals::settledCue($this->company, $later)?->only(['subject_type', 'subject_id']))->toBe(['subject_type' => 'job', 'subject_id' => $job])
        ->and($inDossier())->toBe([$later]);
});
