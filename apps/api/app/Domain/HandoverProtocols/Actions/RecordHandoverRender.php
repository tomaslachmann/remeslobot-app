<?php

namespace App\Domain\HandoverProtocols\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Files\Subjects\Job\JobSubject;
use App\Domain\HandoverProtocols\Events\HandoverProtocolPdfRendered;
use App\Domain\HandoverProtocols\HandoverProtocol;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Záznam renderu PDF podepsaného předávacího protokolu (#1952, vzor `RecordDocumentRender` z #1452): uložený soubor,
 * jeho otisk a čím vznikl. Zapisuje jen systém (job renderu) a jen soubor zakázky protokolu s otiskem jeho obsahu.
 * Nepodepsaný protokol PDF nemá. Protokol má nejvýš jeden render: druhý zápis vrátí ten první a událost
 * `handover_protocol.pdf_rendered` nezdvojí. Vrací záznam, který platí.
 */
final readonly class RecordHandoverRender implements Action, ConcernsNoCustomer, ConfirmUntilGranted, WithoutArea
{
    public const string NOT_SIGNED = 'handover_protocol_not_signed';

    public function __construct(
        public string $protocolId,
        public string $fileId,
        public string $sha256,
        public string $templateVersion,
        public string $rendererVersion,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'PDF předávacího protokolu zapisuje jen systém po vyrenderování.');
        }
        $protocol = HandoverProtocol::query()->findOrFail($this->protocolId);
        if ($protocol->signed_at === null) {
            throw new Rejection(self::NOT_SIGNED, 'PDF má jen podepsaný předávací protokol.');
        }
        $this->assertFileOf($protocol);
        $renderId = (string) Str::uuid7();
        $inserted = DB::table('handover_protocol_renders')->insertOrIgnore([
            'id' => $renderId,
            'company_id' => $context->companyId(),
            'protocol_id' => $protocol->id,
            'file_id' => $this->fileId,
            'sha256' => $this->sha256,
            'template_version' => $this->templateVersion,
            'renderer_version' => $this->rendererVersion,
            'rendered_at' => now(),
        ]);
        if ($inserted === 1) {
            $protocol->recorded($context, HandoverProtocolPdfRendered::class, ['file_id' => $this->fileId, 'render_id' => $renderId]);
        }
        $render = DB::table('handover_protocol_renders')->where('protocol_id', $protocol->id)->first(['id', 'file_id']);

        return ['protocol_id' => $protocol->id, 'render_id' => $render?->id, 'file_id' => $render?->file_id];
    }

    /**
     * Do neměnného řádku jde jen soubor zakázky protokolu s otiskem, který sedí s uloženým obsahem.
     *
     * @throws Rejection
     */
    private function assertFileOf(HandoverProtocol $protocol): void
    {
        $sha256 = DB::table('files')->join('file_objects', function (JoinClause $join) {
            $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
        })->where('files.id', $this->fileId)->where('files.subject_type', (new JobSubject)->name())->where('files.subject_id', $protocol->job_id)
            ->value('file_objects.sha256');
        if (! is_string($sha256) || ! hash_equals($sha256, $this->sha256)) {
            throw new Rejection('render_file_mismatch', 'Soubor PDF nepatří zakázce protokolu nebo nesedí jeho otisk.');
        }
    }
}
