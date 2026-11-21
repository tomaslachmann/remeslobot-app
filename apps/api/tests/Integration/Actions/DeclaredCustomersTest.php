<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Actions\AttachFile;
use App\Domain\Files\Internal\Actions\DeleteFile;
use App\Domain\Files\Internal\Actions\DetachFile;
use App\Domain\Files\Internal\Actions\FinishFile;
use App\Domain\Files\Internal\Actions\ReserveFile;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Origin;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Proposals\Actions\DeferFollowUp;
use App\Domain\Proposals\Actions\FollowUpProposal;
use App\Domain\Proposals\Actions\RecordExecutedStep;
use App\Domain\Proposals\Actions\SettleProposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Domain\Rooms\Outbound\Actions\RecordDispatch;
use App\Domain\Rooms\Outbound\Actions\RecordLookup;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\Actions\RequeueOverInitiatedLimit;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Actions\AgreeRule;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Proposals;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Akce nad agregátem se zákazníkem deklarují zákazníka z načteného agregátu (review #348, kolo 2,
 * S1 a L1): soubory se subjektem, přílohy, zprávy ve frontě odchozích, kroky nad návrhem a zápisy
 * zakázek. Pod stropem zákazníka B (i s povolením pro všechny) akce nad agregátem zákazníka A
 * neprojde (`outside_ceiling_scope`) a nic se neprovede.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
});

/**
 * Agregáty zákazníka A: zpráva v jeho místnosti, soubor k jeho zakázce s přílohou a návrh v místnosti.
 *
 * @return array{scene: Appointments, message: string, file: string, object: string, attachment: string, proposal: string}
 */
function customerAggregates(): array
{
    $scene = Appointments::scene();
    $received = Rooms::sms($scene->company, '777123456');
    $files = app(Files::class);
    $file = $files->storeTrusted(Actor::system($scene->company->id), FileFixtures::stream(FileFixtures::png()), 'job', $scene->jobId, 'communication');

    return [
        'scene' => $scene,
        'message' => (string) $received->messageId,
        'file' => $file,
        'object' => (string) CompanyContext::run($scene->company->id, fn () => DB::table('files')->where('id', $file)->value('object_id')),
        'attachment' => $files->attach(Actor::system($scene->company->id), (string) $received->messageId, $file),
        'proposal' => Proposals::question($scene->company, (string) $received->roomId),
    ];
}

it('akce nad agregátem zákazníka A deklaruje zákazníka A a pod stropem zákazníka B se neprovede', function (Closure $action) {
    $a = customerAggregates();
    $scene = $a['scene'];
    $b = $scene->otherCustomer();
    GrantedAreas::install(true);
    /** @var Action&ConcernsCustomer $subject */
    $subject = $action($a, $b);

    $result = app(Actions::class)->run(GateCeiling::under($b->assistant(), $subject::class, $b->customerId), $subject);

    expect(CompanyContext::run($scene->company->id, fn () => $subject->customerId()))->toBe($scene->customerId)
        ->and([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, VerdictCeiling::OUTSIDE_SCOPE]);
})->with([
    'příloha ke zprávě' => [fn (array $a) => new AttachFile($a['message'], $a['file'])],
    'odebrání přílohy' => [fn (array $a) => new DetachFile($a['attachment'])],
    'rezervace souboru k zakázce' => [fn (array $a) => new ReserveFile(hash('sha256', 'x'), 'image/png', 1, 'job', $a['scene']->jobId, 'communication', Origin::System)],
    'smazání souboru' => [fn (array $a) => new DeleteFile($a['file'])],
    'dokončení souboru' => [fn (array $a) => new FinishFile($a['object'], $a['file'])],
    'poslat mimo strop' => [fn (array $a) => new RequeueOverInitiatedLimit($a['message'], 1, $a['proposal'])],
    'poslat znovu' => [fn (array $a) => new RequeueMessage($a['message'], $a['proposal'])],
    'převzetí dispečerem' => [fn (array $a) => new ClaimMessage($a['message'])],
    'výsledek odeslání' => [fn (array $a) => new RecordDispatch($a['message'], 1, OutboundStatus::Sent)],
    'dohledání' => [fn (array $a) => new RecordLookup($a['message'], 1)],
    'navazující krok návrhu' => [fn (array $a) => new FollowUpProposal($a['proposal'])],
    'odklad navazujícího kroku' => [fn (array $a) => new DeferFollowUp($a['proposal'])],
    'vyřízení návrhu' => [fn (array $a) => new SettleProposal($a['proposal'], SettlementOutcome::Approved)],
    'krok řetězu návrhu' => [fn (array $a) => new RecordExecutedStep($a['proposal'], 0)],
    'založení zakázky' => [fn (array $a) => new CreateJob($a['scene']->customerId, 'Nová podlaha')],
    'kontakt zakázky' => [fn (array $a, Appointments $b) => new AddJobContact($a['scene']->jobId, $b->customerId)],
    'místo realizace zakázky' => [fn (array $a) => new SetJobSite($a['scene']->jobId, 'Dlouhá 12, Kolín')],
]);

// Dohodu navrhuje jen parťák řemeslníka (zákaznický ji nemá vůbec); i jeho strop zákazníka B dohodu pro zákazníka A nepustí (#261, review #1265 L5).
it('dohoda pro zákazníka A nebo jeho zakázku deklaruje zákazníka A a pod stropem zákazníka B se neprovede', function (string $scopeType) {
    $scene = Appointments::scene();
    $b = $scene->otherCustomer();
    $rule = new AgreeRule('free', $scopeType, $scopeType === 'person' ? $scene->customerId : $scene->jobId, 'Na koupelně se nespěchá.', 'sentence');

    $result = app(Actions::class)->run(GateCeiling::under($scene->assistantFor(), AgreeRule::class, $b->customerId), $rule);

    expect(CompanyContext::run($scene->company->id, fn () => $rule->customerId()))->toBe($scene->customerId)
        ->and([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, VerdictCeiling::OUTSIDE_SCOPE]);
})->with(['person', 'job']);

it('akce zákazníka bez zákazníka (místnost bez člověka) rozsah zákazníka A nepřejde ani s povolením pro všechny', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true);
    $anonymous = Rooms::hiddenCall($scene->company, 'hovor-bez-cisla');
    $roomId = (string) $anonymous->roomId;
    $queue = new QueueMessage($roomId, 'sms', (string) $anonymous->messageId, 'Dobrý den, ozveme se.', InitiatedBy::Assistant, false, 'cizi-mistnost', CompanyWindow::NAME);

    // Tah v rozhovoru se zákazníkem A, nástroj zařadí zprávu do cizí místnosti bez člověka (review #348, kolo 3, S1).
    $result = app(Actions::class)->run(GateCeiling::under($scene->assistant(), QueueMessage::class, $scene->customerId), $queue);

    expect(CompanyContext::run($scene->company->id, fn () => $queue->customerId()))->toBeNull()
        ->and([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, VerdictCeiling::OUTSIDE_SCOPE])
        ->and(CompanyContext::run($scene->company->id, fn () => RoomMessage::query()->where('room_id', $roomId)->where('direction', MessageDirection::Outbound->value)->count()))->toBe(0);
});
