<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\ProposePersonErasure\ProposePersonErasureTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\EraseSignedPerson;
use App\Domain\Proposals\Commands\ErasePerson\ErasePersonCommand;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\InvoiceReminders;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Signatures\DeviceKey;

/*
 * Výmaz člověka od Báry (#1568, zakladatel: „Bára kartou s Face ID (Doporučeno)“) přes šev tahu s fake modelem. Co výmaz
 * smaže v jednotlivých doménách, testují `ErasePerson*Test`; že model pozná, koho a kdy smazat, měří eval.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „smaž ho, chtěl to“ | karta s podpisem: co se smaže, co zůstane, otevřené zakázky, práce bez faktury a nezaplacené faktury; nic se nesmaže |
 * | souhlas s podpisem | člověk vymazaný, Bára řekne výsledek; jméno v kartě ani v záznamech příkazů nezbyde |
 * | odmítnutí, souhlas bez podpisu nebo s podpisem cizího zařízení | nic se nesmaže |
 * | zařízení odhlášené mezi souhlasem a provedením | nic se nesmaže |
 * | faktura celá dobropisovaná | zakázka je na kartě zase bez faktury; po částečném dobropisu ne |
 * | nezaplacená faktura u zakázky i bez ní, i částečně zaplacená | karta řekne její číslo; zaplacenou, stornovanou ani cizí ne |
 * | člověk se mezitím sloučil | neprovedeno; nová karta je pro výsledného |
 * | mezitím přibyla zakázka nebo faktura, nebo fakturu někdo zaplatil | neprovedeno, Bára se zeptá znovu |
 * | táž žádost podruhé, po změně zakázek | jedna karta; nahradí ji karta s novým zněním |
 * | neznámé ID, jméno místo ID, člověk jiné firmy, už vymazaný | karta nevznikne |
 * | zákazník, telefon, Hlídač | nástroj nemají |
 */

uses(CleanDatabase::class);

const ERASURE_CARD = 'Smazat údaje: Karel Horák, +420 602 111 222? Zmizí jméno, kontakty, zprávy i s fotkami, části našeho rozhovoru, kde jsem s jeho údaji pracovala, poznámky, nepřijaté nabídky, nevystavené faktury a dobropisy a dokumenty psané pro něj. '
    .'Zůstanou vystavené doklady, přijaté nabídky, účtenky a všechno podepsané. Budoucí termíny zruším.%s Vrátit se to nedá.';

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->horak = People::create($this->company, 'Karel Horák', '+420602111222');
    BlindFake::knows($this->horak, 'člověk z přípravy testu; hledání, které by ho vrátilo, test vynechává');
    Turns::drainEvents();
    // Řemeslník napíše větu a Bára zavolá nástroj s `$id`; vrátí výsledek nástroje [text, chyba].
    $this->propose = function (?string $id = null): array {
        $model = TradesmanTurns::ask($this->scene, 'Smaž ho, chtěl to.', [
            Reply::withToolCall(ProposePersonErasureTool::NAME, ['person_id' => $id ?? $this->horak], id: 'call_erase'),
            Reply::withText('Potvrď mi to ještě v telefonu.'),
        ]);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->cards = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [ErasePersonCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'outcome' => $card->outcome, 'signed' => $card->requires_signature, 'payload' => json_decode($card->payload, true)])->all());
    $this->sign = function (): void {
        expect(Proposals::approveSigned($this->company, $this->scene->workerId, array_last(($this->cards)())['id'])->ok())->toBeTrue();
        Turns::drainEvents();
    };
    $this->erased = fn (?string $id = null): bool => People::load($this->company, $id ?? $this->horak)['person']->erased_at !== null;
    $this->pay = function (string $invoice, ?int $amount = null): void {
        expect(CompanyActions::run($this->company, new RecordManualPayment($invoice, $amount), actor: Actor::tradesman($this->company->id, $this->scene->workerId))->ok())->toBeTrue();
    };
    // V hotovosti: bezhotovostní faktura by chtěla bankovní účet firmy.
    $this->bill = fn (string $job): string => InvoiceReminders::issued($this->company, $job, PaymentMethod::Cash);
    $this->move = function (string $job, JobStatus $status): void {
        expect(Jobs::asTradesman($this->company, new OverrideJobStatus($job, $status, Jobs::load($this->company, $job)->version))->ok())->toBeTrue();
    };
});

afterEach(fn () => Turns::repairInserts());

it('karta s podpisem řekne, co se smaže a co zůstane; bez souhlasu se nic nesmaže', function () {
    $result = ($this->propose)("people/{$this->horak}");
    [$card] = ($this->cards)();

    expect($card['payload']['text'])->toBe(sprintf(ERASURE_CARD, ''))
        ->and($result)->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['signed'])->toBeTrue()
        ->and($card['status'])->toBe('pending')
        ->and($card['payload']['command'])->toEqual(['type' => ErasePersonCommand::NAME, 'input' => ['person_id' => $this->horak, 'open_job_ids' => [], 'unbilled_job_ids' => [], 'unpaid_invoice_ids' => []]])
        ->and(($this->erased)())->toBeFalse();
});

it('kartu výmazu nejde schválit dohodou', function () {
    expect(app(ErasePersonCommand::class))->not->toBeInstanceOf(GrantedByAgreement::class)
        ->and(app(ErasePersonCommand::class)->requiresSignature())->toBeTrue();
});

it('karta předem jmenuje otevřené zakázky a domluvenou i hotovou práci bez faktury; vyfakturovanou a poptávku jako dluh ne', function () {
    $enquiry = Jobs::create($this->company, $this->horak, 'Kuchyň');
    $agreed = Jobs::create($this->company, $this->horak, 'Koupelna');
    $done = Jobs::create($this->company, $this->horak, 'Terasa');
    $billed = Jobs::create($this->company, $this->horak, 'Chodba');
    ($this->move)($agreed, JobStatus::Agreed);
    ($this->move)($done, JobStatus::Completed);
    ($this->pay)(($this->bill)($billed));
    ($this->move)($billed, JobStatus::Completed);

    ($this->propose)();
    [$card] = ($this->cards)();

    expect($card['payload']['text'])->toBe(sprintf(ERASURE_CARD, ' Otevřené zakázky uzavřu: „Kuchyň“, „Koupelna“. Zatím bez faktury: „Koupelna“, „Terasa“. Po smazání už ji vystavit nepůjde.'))
        ->and($card['payload']['command']['input']['open_job_ids'])->toBe([$enquiry, $agreed])
        ->and($card['payload']['command']['input']['unbilled_job_ids'])->toBe([$agreed, $done]);
});

it('karta řekne nezaplacené faktury člověka u zakázky i bez ní; zaplacenou, stornovanou ani cizí ne', function () {
    $billed = fn (string $title, ?string $person = null): string => ($this->bill)(Jobs::create($this->company, $person ?? $this->horak, $title));
    $partly = $billed('Koupelna');
    $direct = $billed('Terasa');
    $paid = $billed('Chodba');
    $billed('Kuchyň', People::create($this->company, 'Jan Novák', '+420602333444'));
    $credited = DocumentDrafts::create($this->company, job: Jobs::create($this->company, $this->horak, 'Sklep'));
    GoldenDocuments::issue($this->company, $credited, CreditNotes::INVOICE);
    expect(CreditNotes::issue($this->company, $credited, [CreditNotes::quantity(1, '1'), CreditNotes::quantity(2, '8')], -1513000)->ok())->toBeTrue();
    ($this->pay)($partly, 100000);
    ($this->pay)($paid);
    PersonDocuments::move($this->company, $direct, $this->horak);

    ($this->propose)();
    [$card] = ($this->cards)();

    $numbers = CompanyContext::run($this->company->id, fn () => array_map(fn (string $id): ?string => IssuedPayment::numberOf(Document::query()->findOrFail($id)), [$partly, $direct]));
    expect($card['payload']['text'])->toEndWith(' Nezaplacené faktury po smazání už zákazníkovi nepřipomenu: '.implode(', ', $numbers).'. Vrátit se to nedá.')
        ->and($card['payload']['command']['input']['unpaid_invoice_ids'])->toBe([$partly, $direct]);
});

it('z víc než pěti zakázek karta vyjmenuje pět a řekne počet', function () {
    foreach (range(1, 6) as $number) {
        Jobs::create($this->company, $this->horak, "Práce {$number}");
    }

    ($this->propose)();

    expect(($this->cards)()[0]['payload']['text'])->toContain('uzavřu: „Práce 1“, „Práce 2“, „Práce 3“, „Práce 4“, „Práce 5“ a další (celkem 6).');
});

it('celá cesta: věta, karta, podpis, výmaz a odpověď; jméno nezbyde v kartě ani v záznamech příkazů a faktura zůstane', function () {
    $job = Jobs::create($this->company, $this->horak, 'Koupelna Horák');
    $invoice = ($this->bill)($job);
    ($this->propose)();

    // Tah s výsledkem pustí test sám, ne úloha uvnitř konzumentů.
    Queue::fake();
    ($this->sign)();
    $model = FakeModel::swap([Reply::withText('Smazáno, doklady zůstaly.')]);
    TradesmanTurns::run($this->scene);

    [$card] = ($this->cards)();
    $invocation = CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', EraseSignedPerson::class)->sole());
    $mentions = fn (string $table): int => DB::connection(Connections::OWNER)->table($table)->where('company_id', $this->company->id)->whereRaw("{$table}::text like '%Horák%'")->count();
    expect(($this->erased)())->toBeTrue()
        ->and([$invocation->actor_kind, $invocation->actor_id, $invocation->outcome])->toBe(['tradesman', $this->scene->workerId, 'ok'])
        ->and([$card['outcome'], $card['payload']['text']])->toBe(['approved', ''])
        ->and(TradesmanTurns::outcomeAnswer($this->scene))->toBe('Schváleno, je to hotové. '.ErasePersonCommand::DONE)
        ->and($model->prompts())->not->toBe([])
        ->and(array_last(TradesmanTurns::entries($this->scene)))->toMatchArray([0 => 'text_assistant', 1 => ['text' => 'Smazáno, doklady zůstaly.']])
        ->and(array_map($mentions, ['proposals', 'action_invocations', 'persons', 'jobs']))->toBe([0, 0, 0, 0])
        ->and(Jobs::load($this->company, $job)->status)->toBe(JobStatus::Lost)
        ->and(DocumentDrafts::load($this->company, $invoice)->state)->toBe(Document::ISSUED);
});

it('odmítnutá karta, souhlas bez podpisu ani s podpisem cizího zařízení nic nesmaže', function (Closure $answer) {
    ($this->propose)();

    $answer->call($this, ($this->cards)()[0]['id']);
    Turns::drainEvents();

    expect(($this->erased)())->toBeFalse();
})->with([
    'odmítnutá' => [function (string $card) {
        expect(Proposals::answer($this->company, $this->scene->workerId, $card, ['decision' => 'decline'])->ok())->toBeTrue();
    }],
    'bez podpisu' => [function (string $card) {
        expect(Proposals::answer($this->company, $this->scene->workerId, $card, ['decision' => 'approve'])->rejectionCode(''))->toBe('signature_required');
    }],
    'cizí podpis' => [function (string $card) {
        $hash = Proposals::load($this->company, $card)->payload_hash;
        $signature = DeviceKey::registeredFor(Companies::user()->id)
            ->sign(ProposalSignature::message($this->company->id, $card, $hash, ['decision' => 'approve']));
        expect(Proposals::answer($this->company, $this->scene->workerId, $card, ['decision' => 'approve'], new DeviceSignature($hash, $signature))->ok())->toBeFalse();
    }],
]);

it('zařízení odhlášené mezi souhlasem a provedením výmaz zastaví: podpis ověřuje i akce', function () {
    ($this->propose)();
    $card = ($this->cards)()[0]['id'];
    $hash = Proposals::load($this->company, $card)->payload_hash;
    $key = DeviceKey::registeredFor($this->scene->workerId);
    $signature = $key->sign(ProposalSignature::message($this->company->id, $card, $hash, ['decision' => 'approve']));
    expect(Proposals::answer($this->company, $this->scene->workerId, $card, ['decision' => 'approve'], new DeviceSignature($hash, $signature))->ok())->toBeTrue();
    $key->revoke($this->scene->workerId);

    Turns::drainEvents();

    expect(CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', EraseSignedPerson::class)->sole()->outcome))->toBe('rejected_signature')
        ->and(($this->cards)()[0]['outcome'])->toBe('failed')
        ->and(($this->erased)())->toBeFalse();
});

it('zakázka s celou dobropisovanou fakturou je na kartě zase bez faktury, s částečně dobropisovanou ne', function (array $corrections, int $payable, bool $unbilled) {
    $job = Jobs::create($this->company, $this->horak, 'Terasa');
    ($this->move)($job, JobStatus::Completed);
    $invoice = DocumentDrafts::create($this->company, job: $job);
    GoldenDocuments::issue($this->company, $invoice, CreditNotes::INVOICE);
    expect(CreditNotes::issue($this->company, $invoice, $corrections, $payable)->ok())->toBeTrue();

    ($this->propose)();

    expect(($this->cards)()[0]['payload']['command']['input']['unbilled_job_ids'])->toBe($unbilled ? [$job] : []);
})->with([
    'celá' => [[CreditNotes::quantity(1, '1'), CreditNotes::quantity(2, '8')], -1513000, true],
    'jen část' => [[CreditNotes::quantity(2, '1')], -65000, false],
]);

it('člověk se mezitím sloučil: karta se neprovede a nová je pro výsledného', function () {
    ($this->propose)();
    People::merge($this->company, $this->horak, $this->scene->customerId);

    ($this->sign)();

    expect(($this->cards)()[0]['outcome'])->toBe('failed')
        ->and(($this->erased)($this->scene->customerId))->toBeFalse()
        ->and(TradesmanTurns::outcomeAnswer($this->scene))->toStartWith('Schváleno, ale nešlo to: ');

    ($this->propose)();

    expect(array_last(($this->cards)())['payload']['command']['input'])->toMatchArray(['person_id' => $this->scene->customerId, 'open_job_ids' => [$this->scene->jobId]]);
});

it('když se zakázky nebo faktury od návrhu změnily, nic se nesmaže a řemeslník se to dozví', function (Closure $change) {
    $job = Jobs::create($this->company, $this->horak, 'Koupelna');
    ($this->move)($job, JobStatus::Completed);
    $unpaid = ($this->bill)(Jobs::create($this->company, $this->horak, 'Chodba'));
    ($this->propose)();

    $change->call($this, $job, $unpaid);
    ($this->sign)();

    expect(($this->cards)()[0]['outcome'])->toBe('failed')
        ->and(($this->erased)())->toBeFalse()
        ->and(TradesmanTurns::outcomeAnswer($this->scene))->toBe('Schváleno, ale nešlo to: '.ErasePersonCommand::CHANGED_TEXT);
})->with([
    'nová zakázka' => [function (string $job) {
        Jobs::create($this->company, $this->horak, 'Terasa');
    }],
    'vystavená faktura' => [function (string $job) {
        ($this->pay)(($this->bill)($job));
    }],
    'zaplacená faktura' => [function (string $job, string $unpaid) {
        ($this->pay)($unpaid);
    }],
]);

it('totéž podruhé druhou kartu nezaloží; po změně zakázek ji nahradí nová', function () {
    ($this->propose)();
    ($this->propose)();
    expect(($this->cards)())->toHaveCount(1);

    Jobs::create($this->company, $this->horak, 'Terasa');
    ($this->propose)();

    expect(array_column(($this->cards)(), 'status'))->toBe(['withdrawn', 'pending']);
});

it('karta nevznikne pro člověka, kterého ve firmě nenajde, ani pro už vymazaného', function (Closure $person, string $text) {
    $id = $person->call($this);
    BlindFake::knows($id, 'schválně poslané id: test hlídá, že ho kód odmítne');

    expect(($this->propose)($id))->toBe([$text, true])
        ->and(($this->cards)())->toBe([]);
})->with([
    'jméno místo ID' => [fn () => 'Karel Horák', ProposePersonErasureTool::FIND_PERSON],
    'neznámé ID' => [fn () => (string) Str::uuid7(), ProposePersonErasureTool::FIND_PERSON],
    'člověk jiné firmy' => [fn () => People::create(Companies::create('Jiná firma'), 'Karel Horák', '+420602111222'), ProposePersonErasureTool::FIND_PERSON],
    'už vymazaný' => [function () {
        expect(Jobs::asTradesman($this->company, new ErasePerson($this->horak))->ok())->toBeTrue();

        return $this->horak;
    }, ProposePersonErasureTool::NOT_PROPOSED.'Údaje tohoto člověka jsou vymazané, nic k němu zapsat nejde.'],
]);

it('nástroj má jen řemeslník: zákazník, telefon ani Hlídač výmaz nenavrhnou', function () {
    $with = array_filter(AssistantMode::cases(), fn (AssistantMode $mode) => in_array(ProposePersonErasureTool::NAME, array_map(fn (TurnTool $tool) => $tool->name(), app(TurnTools::class)->forMode($mode)), true));

    expect(array_values($with))->toBe([AssistantMode::Tradesman]);
});
