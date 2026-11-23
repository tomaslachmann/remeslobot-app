<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Druh záznamu `invoices` (#52 část B2): vlastník v šuplíku vidí vystavené faktury se stavem úhrady, aby Bára
 * věděla, k čemu „Novák zaplatil“ zapsat. Finance jen majitel (zakladatel 9. 11. 2026): člen nevidí nic.
 * Částky v haléřích; faktury jsou vystavené 5. 11. 2026 se splatností 14 dní.
 */

uses(CleanDatabase::class);

/**
 * Firma s vlastníkem, dvěma fakturami Jana Nováka (2 375 Kč a 1 200 Kč) a jednou Petra Dvořáka (4 800 Kč). Novák
 * první fakturu zaplatil napůl (1 000 Kč), Dvořák celou. Dnes je 10. 11. 2026.
 *
 * @return array{company: Company, owner: User, novak: string, partly: string, untouched: string, paid: string}
 */
function invoicesScene(string $name = 'Hájek podlahy'): array
{
    test()->travelTo(Appointments::at('2026-11-05 10:00'));
    $company = Companies::create($name);
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $novak = DocumentDrafts::job($company);
    $dvorak = Jobs::create($company, People::create($company, 'Petr Dvořák', '+420777888999'), 'Oprava parket');
    $issue = function (string $job, int $payable) use ($company): string {
        $id = DocumentDrafts::create($company, job: $job);
        expect(CompanyActions::run($company, new IssueDocumentContent($id, lumpSum: $payable))->ok())->toBeTrue();
        test()->travel(1)->minutes();

        return $id;
    };
    $partly = $issue($novak, 237500);
    $untouched = $issue($novak, 120000);
    $paid = $issue($dvorak, 480000);
    foreach ([[$partly, 100000], [$paid, null]] as [$id, $amount]) {
        expect(CompanyActions::run($company, new RecordManualPayment($id, $amount), actor: Actor::tradesman($company->id, $owner->id))->ok())->toBeTrue();
    }
    test()->travelTo(Appointments::at('2026-11-10 10:00'));

    return ['company' => $company, 'owner' => $owner, 'novak' => $novak, 'partly' => $partly, 'untouched' => $untouched, 'paid' => $paid];
}

/** @param  Closure(RecordKinds, Actor): mixed  $read */
function invoicesAs(Company $company, User $user, Closure $read): mixed
{
    return CompanyContext::run($company->id, fn () => $read(app(RecordKinds::class), Actor::assistantFor($company->id, $user->id)));
}

/** @param  array<string, mixed>  $filters */
function invoicesList(Company $company, User $user, array $filters = []): RecordPage
{
    return invoicesAs($company, $user, fn (RecordKinds $kinds, Actor $as) => $kinds->list($kinds->query('invoices', $filters), $as));
}

function invoicesSearch(Company $company, User $user, string $text): RecordPage
{
    return invoicesAs($company, $user, fn (RecordKinds $kinds, Actor $as) => $kinds->search(new TextQuery($text), $kinds->query('invoices', []), $as));
}

/** @return array<string, mixed>|null */
function invoicesRead(Company $company, User $user, string $id): ?array
{
    return invoicesAs($company, $user, fn (RecordKinds $kinds, Actor $as) => $kinds->read("invoices/{$id}", $as));
}

/** @return list<string> */
function invoiceIds(RecordPage $page): array
{
    return array_map(fn (RecordRow $row) => $row->address->id, $page->items);
}

it('vlastník vidí faktury s číslem, částkou, zbytkem a stavem úhrady; přečtená faktura nese adresy zakázky a zákazníka', function () {
    ['company' => $company, 'owner' => $owner, 'novak' => $novak, 'partly' => $partly, 'untouched' => $untouched, 'paid' => $paid] = invoicesScene();
    $customer = CompanyContext::run($company->id, fn () => DB::table('jobs')->where('id', $novak)->value('customer_person_id'));

    $listed = invoicesList($company, $owner);
    $read = invoicesRead($company, $owner, $partly);

    expect(invoiceIds($listed))->toBe([$paid, $untouched, $partly])
        ->and($listed->count)->toBe(3)
        ->and(array_map(fn (RecordRow $row) => [$row->title, $row->subtitle, $row->status], $listed->items))->toBe([
            ['Faktura 2026000003', '4 800 Kč, splatnost 2026-11-19', 'paid'],
            ['Faktura 2026000002', '1 200 Kč, zbývá 1 200 Kč, splatnost 2026-11-19', 'payable'],
            ['Faktura 2026000001', '2 375 Kč, zbývá 1 375 Kč, splatnost 2026-11-19', 'payable'],
        ])
        ->and($read)->toBe([
            'address' => "invoices/{$partly}",
            'number' => '2026000001',
            'type' => 'invoice',
            'issue_date' => '2026-11-05',
            'due_date' => '2026-11-19',
            'payable_hellers' => 237500,
            'outstanding_hellers' => 137500,
            'currency' => 'CZK',
            'billing_state' => 'payable',
            'job' => "jobs/{$novak}",
            'customer' => "people/{$customer}",
        ]);
});

it('filtruje stav úhrady, zakázku a zákazníka a hledá jménem zákazníka', function () {
    ['company' => $company, 'owner' => $owner, 'novak' => $novak, 'partly' => $partly, 'untouched' => $untouched, 'paid' => $paid] = invoicesScene();
    $customer = CompanyContext::run($company->id, fn () => DB::table('jobs')->where('id', $novak)->value('customer_person_id'));

    expect(invoiceIds(invoicesList($company, $owner, ['billing_state' => 'payable'])))->toBe([$untouched, $partly])
        ->and(invoiceIds(invoicesList($company, $owner, ['billing_state' => 'paid'])))->toBe([$paid])
        ->and(invoicesList($company, $owner, ['billing_state' => 'overdue'])->count)->toBe(0)
        ->and(invoiceIds(invoicesList($company, $owner, ['job_id' => $novak])))->toBe([$untouched, $partly])
        ->and(invoiceIds(invoicesList($company, $owner, ['person_id' => $customer])))->toBe([$untouched, $partly])
        ->and(invoicesList($company, $owner, ['person_id' => $customer, 'billing_state' => 'paid'])->count)->toBe(0)
        ->and(invoiceIds(invoicesSearch($company, $owner, 'novak')))->toBe([$untouched, $partly])
        ->and(invoiceIds(invoicesSearch($company, $owner, 'Dvořák')))->toBe([$paid])
        ->and(invoicesSearch($company, $owner, 'xyzzy')->count)->toBe(0);

    // Den po splatnosti jsou nezaplacené faktury po splatnosti; zaplacená zůstává zaplacená.
    test()->travelTo(Appointments::at('2026-11-20 10:00'));
    expect(invoiceIds(invoicesList($company, $owner, ['billing_state' => 'overdue'])))->toBe([$untouched, $partly])
        ->and(invoicesList($company, $owner, ['billing_state' => 'payable'])->count)->toBe(0)
        ->and(invoicesRead($company, $owner, $partly)['billing_state'] ?? null)->toBe('overdue');
});

it('koncept, dobropis ani faktura jiné firmy mezi fakturami nejsou', function () {
    ['company' => $company, 'owner' => $owner, 'novak' => $novak, 'partly' => $partly, 'untouched' => $untouched, 'paid' => $paid] = invoicesScene();
    $draft = DocumentDrafts::create($company, job: $novak);
    $creditNote = DocumentDrafts::create($company, CreditNoteType::NAME, $novak, $partly);
    expect(CompanyActions::run($company, new IssueDocumentContent($creditNote, lumpSum: 10000))->ok())->toBeTrue();
    ['company' => $other, 'owner' => $otherOwner, 'partly' => $foreign] = invoicesScene('Novák instalace');
    Companies::addMember($other, $owner);

    expect(invoiceIds(invoicesList($company, $owner)))->toBe([$paid, $untouched, $partly])
        ->and(invoicesRead($company, $owner, $draft))->toBeNull()
        ->and(invoicesRead($company, $owner, $creditNote))->toBeNull()
        ->and(invoicesRead($other, $otherOwner, $foreign))->not->toBeNull()
        ->and(invoicesRead($company, $owner, $foreign))->toBeNull()
        ->and(invoiceIds(invoicesSearch($company, $owner, 'novak')))->not->toContain($foreign);
});

it('člen firmy nevidí žádnou fakturu: finance jen majitel', function () {
    ['company' => $company, 'owner' => $owner, 'partly' => $partly] = invoicesScene();
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');

    expect(invoicesList($company, $owner)->count)->toBe(3)
        ->and(invoicesList($company, $member)->toArray())->toBe(['items' => [], 'count' => 0, 'next_cursor' => null])
        ->and(invoicesList($company, $member, ['billing_state' => 'payable'])->count)->toBe(0)
        ->and(invoicesSearch($company, $member, 'novak')->count)->toBe(0)
        ->and(invoicesRead($company, $member, $partly))->toBeNull();
});
