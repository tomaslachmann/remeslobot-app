<?php

use App\Domain\CustomerPortal\Messages\DerivedLinkTokens;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\DiscardPaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Paper;
use App\Domain\Papers\Pdf\RenderPaperPdf;
use App\Domain\Papers\Sending\AttachedPaper;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Appointments;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Odeslané dokumenty v portálu (tabulka chování #2288): zákazník vidí jen verzi, kterou mu odnesla zpráva. Render PDF je
 * fake (phpunit.xml).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | dokument odešel | oddíl „Dokumenty“, název a PDF odeslané verze |
 * | dokument neodešel / zpráva ještě čeká / byla vrácená | na stránce není, `?pdf=` vrátí na stránku |
 * | po odeslání upravený | zákazník vidí odeslanou verzi; po novém odeslání jen tu novou |
 * | po odeslání zahozený | z portálu zmizí |
 * | dokument jiné zakázky téhož zákazníka, dokument bez zakázky | odkaz zakázky ho neukáže; dokument bez zakázky ukáže odkaz na člověka |
 * | odkaz jiného zákazníka | dokument neukáže ani jeho PDF nedá; neplatný odkaz je 404 |
 * | zakázka dostane jiného zákazníka | nový zákazník dokument poslaný předchozímu nevidí |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    WriteCustomerScene::bindOutbound();
    Proposals::registerTestModules();
    Queue::fake();
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    ['person' => $this->customer, 'room' => $this->room] = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    $this->job = Jobs::create($this->company, $this->customer, 'Koupelna Nováková');
    $this->run = fn ($action) => tap(CompanyActions::run($this->company, $action, actor: $this->scene->tradesman()), fn ($result) => expect($result->ok())->toBeTrue());
    // Dokument s hotovým PDF první verze.
    $this->paper = function (?string $job, ?string $person = null, string $title = 'Záruční list'): string {
        $id = CompanyActions::string(($this->run)(new CreatePaper($job, $person, $title, [['type' => 'paragraph', 'slots' => ['text' => 'Záruka 24 měsíců.']]], []))->data['paper_id'] ?? null, 'Dokument nevznikl.');
        ($this->render)($id);

        return $id;
    };
    $this->render = fn (string $id, int $number = 1) => app()->call([new RenderPaperPdf($this->company->id, $id, $number), 'handle']);
    $this->version = fn (string $id): string => CompanyContext::run($this->company->id, fn () => Paper::query()->findOrFail($id)->latestVersion()->id);
    $this->link = fn (?string $job, ?string $person = null): string => app(PortalLinks::class)->issueLinked($this->scene->tradesman(), $job, $person ?? $this->customer, 'test:'.Str::uuid7());
    // Zpráva s poslední verzí dokumentu, jak ji po schválení předá příkaz karty.
    $this->queue = function (string $id, ?string $job = null): RoomMessage {
        $attached = new AttachedPaper($id, ($this->version)($id));
        $reply = ['text' => 'Posílám dokument. '.PortalMessageLink::PLACEHOLDER, ...$attached->reply(), 'link' => ['kind' => PortalMessageLink::NAME, 'ref' => ($this->link)($job)]];

        return Outbound::queued($this->company, Outbound::send($this->company, $this->room, new ApprovedReply(Proposals::approval($this->company, $this->room), $reply, $this->scene->workerId), InitiatedBy::Tradesman));
    };
    $this->leave = fn () => Outbound::dispatch(now('Europe/Prague')->addMinutes(5)->format('Y-m-d H:i'));
    $this->send = function (string $id, ?string $job = null): void {
        ($this->queue)($id, $job);
        ($this->leave)();
    };
    $this->page = fn (string $link): TestResponse => $this->get('/p/'.DerivedLinkTokens::current($link))->assertOk();
    // `?pdf=` dokumentu, který stránka neukazuje: zpět na stránku, z odpovědi nejde nic poznat.
    $this->noPdf = function (string $link, string $version): void {
        $token = DerivedLinkTokens::current($link);
        $this->get("/p/{$token}?pdf={$version}")->assertStatus(303)->assertRedirect("/p/{$token}");
    };
});

afterEach(fn () => Outbound::resetClock());

it('po odeslání vidí zákazník na stránce zakázky název dokumentu a stáhne jeho PDF', function () {
    $id = ($this->paper)($this->job);
    $link = ($this->link)($this->job);
    ($this->page)($link)->assertDontSee('Dokumenty')->assertDontSee('Záruční list');
    ($this->noPdf)($link, ($this->version)($id));

    ($this->send)($id, $this->job);

    ($this->page)($link)->assertSeeInOrder(['Dokumenty', 'Záruční list', 'Stáhnout PDF'])->assertSee('?pdf='.($this->version)($id), false);
    $pdf = $this->get('/p/'.DerivedLinkTokens::current($link).'?pdf='.($this->version)($id))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
    $stored = CompanyContext::run($this->company->id, fn () => DB::table('paper_renders')->where('version_id', ($this->version)($id))->value('sha256'));
    expect(hash('sha256', $pdf->streamedContent()))->toBe($stored);
});

it('zpráva, která ještě čeká nebo ji řemeslník vrátil, dokument neukáže', function (bool $undone) {
    $id = ($this->paper)($this->job);
    $message = ($this->queue)($id, $this->job);
    if ($undone) {
        expect(Outbound::undo($this->company, $message->id)->ok())->toBeTrue();
        ($this->leave)();
    }
    $link = ($this->link)($this->job);

    ($this->page)($link)->assertDontSee('Záruční list');
    ($this->noPdf)($link, ($this->version)($id));
})->with(['čeká' => [false], 'vrácená' => [true]]);

it('po úpravě vidí zákazník odeslanou verzi, novou až po novém odeslání', function () {
    $id = ($this->paper)($this->job);
    $first = ($this->version)($id);
    ($this->send)($id, $this->job);
    ($this->run)(new EditPaper($id, 1, title: 'Záruční list na tři roky'));
    ($this->render)($id, 2);
    $second = ($this->version)($id);
    $link = ($this->link)($this->job);

    ($this->page)($link)->assertSee("?pdf={$first}", false)->assertDontSee('na tři roky');
    ($this->noPdf)($link, $second);

    ($this->send)($id, $this->job);
    ($this->page)($link)->assertSee('Záruční list na tři roky')->assertSee("?pdf={$second}", false)->assertDontSee($first, false);
});

it('zahozený dokument z portálu zmizí', function () {
    $id = ($this->paper)($this->job);
    ($this->send)($id, $this->job);
    ($this->run)(new DiscardPaper($id, 1));

    ($this->page)(($this->link)($this->job))->assertDontSee('Záruční list');
});

it('odkaz ukáže jen svoje dokumenty: zakázka své, člověk ty bez zakázky, cizí odkaz žádný', function () {
    $ofJob = ($this->paper)($this->job);
    $ofPerson = ($this->paper)(null, $this->customer, 'Potvrzení o návštěvě');
    ($this->send)($ofJob, $this->job);
    ($this->send)($ofPerson);
    $stranger = People::create($this->company, 'Petr Dvořák', '+420602555999');

    ($this->page)(($this->link)($this->job))->assertSee('Záruční list')->assertDontSee('Potvrzení o návštěvě');
    ($this->page)(($this->link)(null))->assertSee('Potvrzení o návštěvě')->assertDontSee('Záruční list');
    ($this->page)(($this->link)(Jobs::create($this->company, $this->customer, 'Kuchyň Nováková')))->assertDontSee('Záruční list');
    foreach ([($this->link)(Jobs::create($this->company, $stranger, 'Kuchyň Dvořák'), $stranger), ($this->link)(null, $stranger)] as $foreign) {
        ($this->page)($foreign)->assertDontSee('Dokumenty');
        ($this->noPdf)($foreign, ($this->version)($ofJob));
        ($this->noPdf)($foreign, ($this->version)($ofPerson));
    }
    $this->get('/p/neplatny-odkaz?pdf='.($this->version)($ofJob))->assertNotFound();
});

it('nový zákazník zakázky nevidí dokument, který dostal předchozí', function () {
    $id = ($this->paper)($this->job);
    ($this->send)($id, $this->job);
    $next = People::create($this->company, 'Petr Dvořák', '+420602555999');
    ($this->run)(new ChangeJobCustomer($this->job, $next, Jobs::load($this->company, $this->job)->version));

    ($this->page)(($this->link)($this->job, $next))->assertDontSee('Záruční list');
});
