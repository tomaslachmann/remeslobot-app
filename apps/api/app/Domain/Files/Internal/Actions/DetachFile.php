<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Files\FileCustomer;
use App\Domain\Files\MessageAttachments;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

final readonly class DetachFile implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $attachmentId) {}

    public function customerId(): ?string
    {
        return FileCustomer::ofAttachment($this->attachmentId);
    }

    public function handle(ActionContext $context): array
    {
        if (! Str::isUuid($this->attachmentId) || ! MessageAttachments::detach($context, $this->attachmentId)) {
            throw new ModelNotFoundException('Soubor nebo související záznam nebyl nalezen.');
        }

        return [];
    }
}
