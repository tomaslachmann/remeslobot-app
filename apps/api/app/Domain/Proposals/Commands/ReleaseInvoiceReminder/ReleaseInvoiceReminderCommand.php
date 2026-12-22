<?php

namespace App\Domain\Proposals\Commands\ReleaseInvoiceReminder;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Documents\Actions\ReleaseInvoiceReminder;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * „Nezaplatil, připomeň“ na kartě o platbě (#1522; zakladatel 22. 12. 2026: „Odejde schválená“): připomínku platby,
 * kterou řemeslník už dřív schválil a která zákazníkovi neodešla, pustí {@see ReleaseInvoiceReminder} za řemeslníka,
 * který odpověděl. Vstup je faktura z karty (`null`, když ji karta nenesla); místnost zákazníka je subjekt karty.
 * Když žádná taková připomínka není, příkaz nic neudělá a novou připraví Bára podle dohody. Podpis zařízení se nežádá:
 * zprávu už jednou schválil.
 */
final readonly class ReleaseInvoiceReminderCommand implements DeferredCommand
{
    public const string NAME = 'release_invoice_reminder';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['document_id'], [], 'invalid_payload');
        PayloadFields::id($input, 'document_id', 'invalid_payload', nullable: true);
        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Připomínku platby jde pustit jen u karty zákazníka.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{document_id: string|null} $input */
        $input = $command->input;

        return $this->actions->run($actor, new ReleaseInvoiceReminder($command->subject->id, $input['document_id']), $command->idempotencyKey);
    }
}
