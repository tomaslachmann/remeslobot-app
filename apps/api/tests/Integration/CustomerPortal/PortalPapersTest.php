<?php

use App\Domain\CustomerPortal\Messages\DerivedLinkTokens;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\DiscardPaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Paper;
use App\Domain\Papers\Pdf\RenderPaperPdf;
use App\Domain\Papers\Sending\AttachedPaper;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Rooms\InitiatedBy;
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
 * | zakázka po odeslání přešla na jiného zákazníka | nový zákazník na odkazu téže zakázky dokument předchozího nevidí ani nestáhne |
 * | odkaz jiného zákazníka | dokument neukáže ani jeho PDF nedá; neplatný odkaz je 404 |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    WriteCustomerScene::bindOutbound();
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
    // Zpráva s poslední verzí dokumentu: řemeslník schválí kartu, odkaz do portálu vydá až příkaz.
    $this->queue = function (string $id): RoomMessage {
        $reply = ['text' => 'Posílám dokument. '.PortalMessageLink::PLACEHOLDER, ...(new AttachedPaper($id, ($this->version)($id)))->reply()];
        $command = CustomerReplyCommand::call(InitiatedBy::Tradesman, $reply, null, OwnTextReply::NAME);
        $card = Proposals::approval($this->company, $this->room, ['type' => $command->name, 'input' => $command->input]);
        Proposals::answer($this->company, $this->scene->workerId, $card, ['decision' => 'approve']);
        WriteCustomerScene::drain();

        return CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('proposal_id', $card)->sole());
    };
    $this->leave = fn () => Outbound::dispatch(now('Europe/Prague')->addMinutes(5)->format('Y-m-d H:i'));
    $this->send = function (string $id): void {
        ($this->queue)($id);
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

    ($this->send)($id);

    ($this->page)($link)->assertSeeInOrder(['Dokumenty', 'Záruční list', 'Stáhnout PDF'])->assertSee('?pdf='.($this->version)($id), false);
    $pdf = $this->get('/p/'.DerivedLinkTokens::current($link).'?pdf='.($this->version)($id))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
    $stored = CompanyContext::run($this->company->id, fn () => DB::table('paper_renders')->where('version_id', ($this->version)($id))->value('sha256'));
    expect(hash('sha256', $pdf->streamedContent()))->toBe($stored);
});

it('zpráva, která ještě čeká nebo ji řemeslník vrátil, dokument neukáže', function (bool $undone) {
    $id = ($this->paper)($this->job);
    $message = ($this->queue)($id);
    if ($undone) {
        $undo = Outbound::undo($this->company, $message->id, $this->scene->tradesman());
        expect($undo->ok())->toBeTrue((string) $undo->reason);
        ($this->leave)();
    }
    $link = ($this->link)($this->job);

    ($this->page)($link)->assertDontSee('Záruční list');
    ($this->noPdf)($link, ($this->version)($id));
})->with(['čeká' => [false], 'vrácená' => [true]]);

it('po úpravě vidí zákazník odeslanou verzi, novou až po novém odeslání', function () {
    $id = ($this->paper)($this->job);
    $first = ($this->version)($id);
    ($this->send)($id);
    ($this->run)(new EditPaper($id, 1, title: 'Záruční list na tři roky'));
    ($this->render)($id, 2);
    $second = ($this->version)($id);
    $link = ($this->link)($this->job);

    ($this->page)($link)->assertSee("?pdf={$first}", false)->assertDontSee('na tři roky');
    ($this->noPdf)($link, $second);

    ($this->send)($id);
    ($this->page)($link)->assertSee('Záruční list na tři roky')->assertSee("?pdf={$second}", false)->assertDontSee($first, false);
});

it('zahozený dokument z portálu zmizí', function () {
    $id = ($this->paper)($this->job);
    ($this->send)($id);
    ($this->run)(new DiscardPaper($id, 1));

    ($this->page)(($this->link)($this->job))->assertDontSee('Záruční list');
});

it('nový zákazník převedené zakázky dokument předchozího nevidí ani nestáhne', function () {
    $id = ($this->paper)($this->job);
    ($this->send)($id);
    ($this->page)(($this->link)($this->job))->assertSee('Záruční list');

    // Zakázku jde převést, až když dosavadní zákaznice nemá platný odkaz.
    $links = CompanyContext::run($this->company->id, fn () => PortalLink::query()->where('job_id', $this->job)->whereNull('revoked_at')->pluck('id')->all());
    foreach ($links as $link) {
        expect(app(PortalLinks::class)->revoke($this->scene->tradesman(), $link)->ok())->toBeTrue();
    }
    // Nový zákazník má vlastní místnost, takže ho dělí jen místnost zprávy, ne chybějící rozhovor.
    ['person' => $dvorak] = WriteCustomerScene::introduced($this->scene, 'Petr Dvořák', '+420602555999');
    ($this->run)(new ChangeJobCustomer($this->job, $dvorak, Jobs::load($this->company, $this->job)->version));

    $link = ($this->link)($this->job, $dvorak);
    ($this->page)($link)->assertDontSee('Dokumenty')->assertDontSee('Záruční list');
    ($this->noPdf)($link, ($this->version)($id));
});

it('odkaz ukáže jen svoje dokumenty: zakázka své, člověk ty bez zakázky, cizí odkaz žádný', function () {
    $ofJob = ($this->paper)($this->job);
    $ofPerson = ($this->paper)(null, $this->customer, 'Potvrzení o návštěvě');
    ($this->send)($ofJob);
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
