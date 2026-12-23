<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Events\EventConsumers;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Actions\AnswerProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\TestCommand;
use Tests\Support\Rooms;

/*
 * Šev 1 (#296 díl C, texty karet z #1570): krok výmazu návrhů přes `ErasePerson` a exekutor návrhů po výmazu.
 *
 * | Návrh | Po výmazu člověka |
 * |---|---|
 * | čekající karta v jeho místnosti, u jeho zakázky | stažená; věta, možnosti i vstup příkazu bez textu |
 * | karta v rozhovoru řemeslníka, jejíž obsah nese jeho ID nebo ID jeho zakázky | stejně |
 * | karta zodpovězená a vyřízená dřív | stav i výsledek zůstanou; věta a slova odpovědi zmizí, i ze vstupu příkazu odpovědi |
 * | rozhodnutí v odpovědi (`approve`) | zůstane |
 * | podepsaná karta | text zmizí; otisk obsahu, rozhodnutí a podpis zůstanou, podpis jde dál ověřit |
 * | důvod stažení dřív stažené karty | bez textu |
 * | odpověď na otázku kvůli zákazníkovi, kterou konzument ještě nepředal | nepředá se; neprovedená karta nespustí tah v rozhovoru |
 * | karta schválená, kterou exekutor ještě neprovedl | neprovede se, výsledek „neprovedeno“, exekutor běží dál |
 * | oznámení o připomínce záznamu Zápisníku jeho zakázky | bez textu, ať záznam smazal krok Zápisníku dřív, nebo později |
 * | karta nad termínem jeho zakázky | stažená, bez textu |
 * | ID, datum, druh otázky, jméno příkazu, čísla | zůstanou |
 * | vstup `RaiseProposal` jeho karty | prázdný, otisk ve výsledku přepočítaný |
 * | karta jiného zákazníka, karta v rozhovoru bez jeho ID, jiná firma | beze změny |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    [$this->company, $this->other] = Companies::two();
    $this->tradesman = Proposals::tradesman($this->company);
    $this->room = Proposals::room($this->company, '+420777000111');
    $this->person = (string) Rooms::room($this->company, $this->room)->person_id;
    $this->job = Jobs::create($this->company, $this->person, 'Koupelna Horáková');
    $this->neighbourRoom = Proposals::room($this->company, '+420777000222');
    $this->neighbour = (string) Rooms::room($this->company, $this->neighbourRoom)->person_id;

    $this->card = fn (string $type, array $payload, string $subjectId, string $subjectType = 'room'): string => Proposals::id(Proposals::raise($this->company, $type, $payload, $subjectId, subjectType: $subjectType));
    $this->load = fn (string $id): array => Proposals::load($this->company, $id)->only(['status', 'payload', 'answer', 'outcome', 'erased_at', 'group_key', 'payload_hash', 'signature_request']);
    $this->erase = function (): void {
        $result = CompanyActions::run($this->company, new ErasePerson($this->person), actor: Actor::tradesman($this->company->id, $this->tradesman));
        expect($result->ok())->toBeTrue($result->reason ?? '');
    };
    $this->inputs = fn (): array => DB::connection(Connections::OWNER)->table('action_invocations')->where('command_type', RaiseProposal::class)
        ->get()->mapWithKeys(fn (object $row) => [(string) (json_decode($row->result, true)['proposal_id'] ?? $row->id) => [json_decode($row->input, true), json_decode($row->result, true)['payload_hash'] ?? null]])->all();
    $this->execute = function (): void {
        app(EventConsumers::class)->run();
        Exceptions::assertNothingReported();
    };
});

it('čekající karty v místnosti a u zakázky vymazaného se stáhnou a přijdou o text, cizí zůstanou', function () {
    Exceptions::fake();
    $question = ($this->card)('question', ['kind' => 'text', 'text' => 'Kdy můžeš k Horákové?', 'options' => ['zítra', 'v pátek']], $this->room);
    $enquiry = ($this->card)('notice', ['text' => 'Poptávka: Jana Horáková, koupelna.', 'job_id' => $this->job], $this->job, 'job');
    $kept = ($this->card)('question', ['kind' => 'text', 'text' => 'Kdy můžeš k Sousedovi?', 'options' => ['zítra']], $this->neighbourRoom);
    $foreignRoom = Proposals::room($this->other, '+420777000111');
    $foreign = Proposals::id(Proposals::raise($this->other, 'notice', ['text' => 'Termín potvrzen: Jana Horáková.'], $foreignRoom));
    $withdrawn = ($this->card)('notice', ['text' => 'Horáková chce slevu.'], $this->room);
    expect(app(DomainProposals::class)->withdraw(Actor::assistant($this->company->id), $withdrawn, 'withdraw-before-erasure')->ok())->toBeTrue();
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $withdrawn)->update(['withdrawal' => json_encode(['reason' => 'price_basis_changed', 'facts' => ['item' => 'Koupelna Horáková', 'count' => 2]])]);
    $before = [($this->load)($kept), Proposals::load($this->other, $foreign)->toArray(), ($this->load)($question)['payload_hash']];

    ($this->erase)();

    $erased = ($this->load)($question);
    expect($erased['status'])->toBe(ProposalStatus::Withdrawn)
        ->and($erased['payload'])->toBe(['kind' => 'text', 'text' => '', 'options' => ['', '']])
        ->and($erased['erased_at'])->not->toBeNull()
        ->and($erased['group_key'])->toBeNull()
        ->and($erased['payload_hash'])->not->toBe($before[2])
        ->and(($this->load)($enquiry))->toMatchArray(['status' => ProposalStatus::Withdrawn, 'payload' => ['text' => '', 'job_id' => $this->job]])
        ->and(($this->load)($kept))->toEqual($before[0])
        ->and(Proposals::load($this->other, $foreign)->toArray())->toBe($before[1])
        // Dřív stažená karta se nestahuje znovu; text ztratí i její důvod stažení, čísla zůstanou.
        ->and(Proposals::load($this->company, $withdrawn)->only(['payload', 'withdrawal']))->toEqual(['payload' => ['text' => ''], 'withdrawal' => ['reason' => '', 'facts' => ['item' => '', 'count' => 2]]])
        ->and(People::events($this->company, 'proposal.withdrawn'))->toHaveCount(3);

    // Vstup příkazu, který kartu založil, text nenese a jeho výsledek má otisk vyprázdněného obsahu.
    $inputs = ($this->inputs)();
    expect($inputs[$question])->toBe([[], $erased['payload_hash']])
        ->and($inputs[$enquiry][0])->toBe([])
        ->and($inputs[$kept][0]['payload']['text'])->toBe('Kdy můžeš k Sousedovi?');

    // Exekutor stažené karty jen zapíše do deníku a vyřídí; vyprázdněný obsah ho nezastaví.
    ($this->execute)();
    expect(array_column(array_column(People::events($this->company, 'proposal.settled'), 'payload'), 'outcome'))->toBe(['withdrawn', 'withdrawn', 'withdrawn'])
        ->and(($this->load)($kept)['status'])->toBe(ProposalStatus::Pending);
});

it('karta v rozhovoru řemeslníka, jejíž obsah nese ID vymazaného nebo jeho zakázky, se vyprázdní; ostatní jeho karty ne', function () {
    $third = People::create($this->company, 'Petr Malý', '+420777000333');
    $merge = ($this->card)('approval', ['command' => ['type' => 'merge_persons', 'input' => ['from_person_id' => $third, 'into_person_id' => $this->person]]], $this->tradesman, 'conversation');
    $enquiry = ($this->card)('notice', ['text' => 'Poptávka: Jana Horáková, koupelna.', 'job_id' => $this->job], $this->tradesman, 'conversation');
    $own = ($this->card)('question', ['kind' => 'text', 'text' => 'Mám ti ráno připomenout nákup?', 'options' => ['ano']], $this->tradesman, 'conversation');
    $elsewhere = ($this->card)('approval', ['command' => ['type' => 'merge_persons', 'input' => ['from_person_id' => $third, 'into_person_id' => $this->neighbour]]], $this->tradesman, 'conversation');
    $before = [($this->load)($own), ($this->load)($elsewhere)];
    expect(($this->load)($merge)['payload']['text'])->toContain('Petr Malý');

    ($this->erase)();

    expect(($this->load)($merge))->toMatchArray([
        'status' => ProposalStatus::Withdrawn,
        'payload' => ['command' => ['type' => 'merge_persons', 'input' => ['from_person_id' => $third, 'into_person_id' => $this->person]], 'text' => ''],
    ])
        ->and(($this->load)($enquiry))->toMatchArray(['status' => ProposalStatus::Withdrawn, 'payload' => ['text' => '', 'job_id' => $this->job]])
        ->and(($this->load)($own))->toEqual($before[0])
        ->and(($this->load)($elsewhere))->toEqual($before[1]);
});

it('vyřízená karta si nechá stav i výsledek a přijde o větu i o slova odpovědi', function () {
    Exceptions::fake();
    $answered = ($this->card)('question', ['kind' => 'text', 'text' => 'Kdy můžeš k Horákové?', 'options' => ['zítra', 'v pátek']], $this->room);
    $chosen = ($this->card)('question', ['kind' => 'text', 'text' => 'A v kolik?', 'options' => ['ráno', 'odpoledne']], $this->room);
    $elsewhere = ($this->card)('question', ['kind' => 'text', 'text' => 'Kdy můžeš k Sousedovi?', 'options' => ['zítra']], $this->neighbourRoom);
    foreach ([[$answered, ['text' => 'Horákové napiš, že v pátek.']], [$chosen, ['option' => 'ráno']], [$elsewhere, ['text' => 'Sousedovi napiš, že zítra.']]] as [$card, $answer]) {
        expect(Proposals::answer($this->company, $this->tradesman, $card, $answer)->ok())->toBeTrue();
    }
    ($this->execute)();
    expect(($this->load)($answered))->toMatchArray(['status' => ProposalStatus::Answered, 'outcome' => SettlementOutcome::Answered, 'answer' => ['text' => 'Horákové napiš, že v pátek.']]);

    ($this->erase)();
    ($this->execute)();

    expect(($this->load)($answered))->toMatchArray([
        'status' => ProposalStatus::Answered, 'outcome' => SettlementOutcome::Answered,
        'payload' => ['kind' => 'text', 'text' => '', 'options' => ['', '']], 'answer' => ['text' => ''],
    ])
        // Možnost otázky napsal parťák, je to text: v odpovědi po ní nezůstane nic.
        ->and(($this->load)($chosen)['answer'])->toBe(['option' => ''])
        ->and(People::events($this->company, 'proposal.withdrawn'))->toBe([]);

    // Slova řemeslníka nezůstanou ani ve vstupu příkazu odpovědi; odpověď na kartu jiného zákazníka zůstává.
    $answers = DB::connection(Connections::OWNER)->table('action_invocations')->where('command_type', AnswerProposal::class)->pluck('input')->map(fn (string $input) => json_decode($input, true))->all();
    expect($answers)->toEqualCanonicalizing([['proposalId' => $answered, 'answer' => null], ['proposalId' => $chosen, 'answer' => null], ['proposalId' => $elsewhere, 'answer' => ['text' => 'Sousedovi napiš, že zítra.']]]);
});

it('schválenou kartu, kterou exekutor ještě neprovedl, po výmazu neprovede a vyřídí jako neprovedenou', function () {
    Exceptions::fake();
    $approved = Proposals::approval($this->company, $this->room, text: 'Poslat Horákové odpověď?');
    $elsewhere = Proposals::approval($this->company, $this->neighbourRoom);
    foreach ([$approved, $elsewhere] as $card) {
        expect(Proposals::answer($this->company, $this->tradesman, $card, ['decision' => 'approve'])->ok())->toBeTrue();
    }

    ($this->erase)();
    ($this->execute)();
    ($this->execute)();

    expect(array_map(fn (array $run) => $run['command']->proposalId, TestCommand::$executed))->toBe([$elsewhere])
        ->and(($this->load)($approved))->toMatchArray([
            'status' => ProposalStatus::Answered, 'outcome' => SettlementOutcome::Failed,
            'payload' => ['text' => '', 'command' => ['type' => 'test_command', 'input' => []]], 'answer' => ['decision' => 'approve'],
        ])
        ->and(($this->load)($elsewhere)['outcome'])->toBe(SettlementOutcome::Approved);
});

it('odpověď na otázku kvůli vymazanému zákazníkovi se už nepředává', function () {
    Turns::registerTestModules();
    $asked = CardAnswers::ask($this->company, $this->room);
    expect(Proposals::answer($this->company, $this->tradesman, $asked, ['option' => CardAnswers::OPTION])->ok())->toBeTrue();
    $relays = fn (): bool => CompanyContext::run($this->company->id, fn () => app(CustomerFollowUp::class)->relaysNow(Proposals::load($this->company, $asked), false));
    expect($relays())->toBeTrue();

    // Výmaz proběhne dřív, než odpověď zpracuje konzument, který by spustil navazující tah.
    ($this->erase)();

    expect($relays())->toBeFalse();
});

it('oznámení o připomínce záznamu Zápisníku u zakázky vymazaného přijde o text i po smazání záznamu', function () {
    $entry = fn (?string $job): string => (string) CompanyActions::run($this->company, new AddNotebookEntry('Nákup', 'zavolat Horákové kvůli dřezu', null, null, $job, 'conversation'), actor: Actor::tradesman($this->company->id, $this->tradesman))->data['entry_id'];
    $reminder = ($this->card)('notice', ['text' => 'Připomínka: zavolat Horákové kvůli dřezu'], $entry($this->job), 'notebook_entry');
    $kept = ($this->card)('notice', ['text' => 'Připomínka: koupit silikon'], $entry(null), 'notebook_entry');
    // Na pořadí kroků nezáleží: záznam, který krok Zápisníku smazal dřív, už zakázku neřekne.
    $deleted = $entry($this->job);
    $orphaned = ($this->card)('notice', ['text' => 'Připomínka: Horáková chce jiný dřez'], $deleted, 'notebook_entry');
    DB::connection(Connections::OWNER)->table('notebook_entries')->where('id', $deleted)->delete();

    ($this->erase)();

    expect(CompanyActions::count($this->company, 'notebook_entries'))->toBe(1)
        ->and(($this->load)($orphaned))->toMatchArray(['status' => ProposalStatus::Withdrawn, 'payload' => ['text' => '']])
        ->and(($this->load)($reminder))->toMatchArray(['status' => ProposalStatus::Withdrawn, 'payload' => ['text' => '']])
        ->and(($this->load)($kept))->toMatchArray(['status' => ProposalStatus::Pending, 'payload' => ['text' => 'Připomínka: koupit silikon'], 'erased_at' => null]);
});

it('karty nad termínem zakázky vymazaného se stáhnou; datum, ID a druh v obsahu zůstanou, slova ne', function () {
    $scene = Appointments::scene($this->company, '777000444');
    $appointment = $scene->held($scene->customer(), Appointments::slot('2027-03-01 09:00'));
    $notice = ($this->card)('notice', ['text' => 'Termín potvrzen: Jana Nováková, 1. března v 9:00.'], $appointment, 'appointment');
    $part = ['starts_at' => '2027-03-02T09:00:00+01:00', 'ends_at' => '2027-03-02T10:00:00+01:00'];
    $time = ['kind' => 'appointment_time', 'appointment_id' => $appointment, 'version' => $scene->load($appointment)->version, 'parts' => [$part], 'held_parts' => [['starts_at' => '2027-03-01T09:00:00+01:00', 'ends_at' => '2027-03-01T10:00:00+01:00']]];
    $question = ($this->card)('question', $time, $appointment, 'appointment');
    $this->person = $scene->customerId;

    ($this->erase)();

    expect(($this->load)($notice))->toMatchArray(['status' => ProposalStatus::Withdrawn, 'payload' => ['text' => '']])
        ->and(($this->load)($question))->toMatchArray(['status' => ProposalStatus::Withdrawn, 'payload' => $time]);
});

it('podepsaná karta přijde o text, ale otisk obsahu, rozhodnutí i podpis jí zůstanou', function () {
    $signed = Proposals::approval($this->company, $this->room, requiresSignature: true, text: 'Poslat Horákové odpověď?');
    $before = Proposals::load($this->company, $signed);
    expect(Proposals::approveSigned($this->company, $this->tradesman, $signed)->ok())->toBeTrue();
    $signature = Proposals::load($this->company, $signed)->signature;

    ($this->erase)();

    $after = Proposals::load($this->company, $signed);
    expect($after->payload)->toBe(['text' => '', 'command' => ['type' => 'test_command', 'input' => []]])
        ->and($after->payload_hash)->toBe($before->payload_hash)
        ->and($after->answer)->toBe(['decision' => 'approve'])
        ->and($after->signature)->toBe($signature)->not->toBeNull()
        // Podepsaná zpráva se skládá z otisku a rozhodnutí: obojí zůstalo, takže ji jde složit znovu stejnou.
        ->and(ProposalSignature::message($this->company->id, $signed, $after->payload_hash, $after->answer))->toBe(ProposalSignature::message($this->company->id, $signed, $before->payload_hash, ['decision' => 'approve']))
        ->and(($this->inputs)()[$signed][1])->toBe($before->payload_hash);
});

it('neprovedená karta z rozhovoru řemeslníka spouští tah, po výmazu člověka, kterého se týkala, už ne', function () {
    $failed = ($this->card)('approval', ['text' => 'Zkusit to?', 'command' => ['type' => 'test_command', 'input' => []]], $this->tradesman, 'conversation');
    expect(Proposals::answer($this->company, $this->tradesman, $failed, ['decision' => 'approve'])->ok())->toBeTrue();
    // Výsledek karty zapsaný přímo: jde o to, co po něm rozhovor udělá, ne o exekutor.
    $owner = DB::connection(Connections::OWNER);
    $owner->table('proposals')->where('id', $failed)->update(['outcome' => 'failed', 'settled_at' => now()]);
    $startsTurn = fn (): bool => CompanyContext::run($this->company->id, fn () => app(CardConversation::class)->startsTurn(Proposals::load($this->company, $failed)));
    expect($startsTurn())->toBeTrue();

    $owner->table('proposals')->where('id', $failed)->update(['erased_at' => now()]);

    expect($startsTurn())->toBeFalse();
});

it('jiná karta provedená těsně před výmazem člověka po něm tah nespustí', function () {
    $done = ($this->card)('approval', ['text' => 'Zavolat Horákové?', 'command' => ['type' => 'test_command', 'input' => []]], $this->tradesman, 'conversation');
    expect(Proposals::answer($this->company, $this->tradesman, $done, ['decision' => 'approve'])->ok())->toBeTrue();
    $owner = DB::connection(Connections::OWNER);
    $at = now();
    $owner->table('proposals')->where('id', $done)->update(['outcome' => 'approved', 'settled_at' => $at]);
    $startsTurn = fn (): bool => CompanyContext::run($this->company->id, fn () => app(CardConversation::class)->startsTurn(Proposals::load($this->company, $done)));
    expect($startsTurn())->toBeTrue();

    // Táž sekunda jako vyřízení: na pořadí časů se nespoléhá.
    $owner->table('proposals')->where('id', $done)->update(['erased_at' => $at]);

    expect($startsTurn())->toBeFalse();
});
