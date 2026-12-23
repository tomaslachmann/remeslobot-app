<?php

namespace App\Domain\Papers\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Papers\Content\PaperContent;
use App\Domain\Papers\Events\PaperCreated;
use App\Domain\Papers\Paper;
use App\Domain\Papers\PaperOwner;
use App\Domain\Papers\PaperVersion;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Založí rozepsaný dokument s první verzí u zakázky, nebo bez ní přímo na člověka (CONTEXT: Dokument, #2285). Nic
 * neposílá, proto je za uživatele volné jako koncept nabídky a protokolu; zákazník dokument nezakládá.
 */
final readonly class CreatePaper implements ConcernsCustomer, CustomerNever, FreeForUser, PersonalInput
{
    /**
     * @param  list<array<string, mixed>>  $blocks  bloky `{"type", "slots"}` bez `id` ({@see PaperContent})
     * @param  list<string>  $signers  kdo má podepsat (`company`, `customer`); prázdný = dokument bez podpisu
     */
    public function __construct(
        public ?string $jobId,
        public ?string $personId,
        public string $title,
        public array $blocks,
        public array $signers = [],
    ) {}

    public function customerId(): ?string
    {
        return PaperOwner::customerId($this->jobId, $this->personId);
    }

    public static function personalInput(): array
    {
        return ['title', 'blocks'];
    }

    /**
     * @throws Rejection vazba není právě jedna, vymazaný nebo sloučený člověk, obsah mimo meze
     * @throws ConflictException zakázka mezitím přešla na jiného zákazníka
     * @throws ModelNotFoundException cizí nebo neexistující zakázka či člověk (404)
     */
    public function handle(ActionContext $context): array
    {
        $owner = PaperOwner::lock($this->jobId, $this->personId);
        $content = PaperContent::checked($this->title, $this->blocks, $this->signers, $owner);
        $paper = Paper::query()->create(['job_id' => $owner->jobId, 'person_id' => $owner->personId, 'title' => $content->title, 'version' => 1]);
        $version = PaperVersion::write($context, $paper, $owner->parties(), $content);

        return [...$paper->recorded($context, PaperCreated::class, ['number' => $version->number, 'block_count' => count($content->blocks)]), 'number' => $version->number];
    }
}
