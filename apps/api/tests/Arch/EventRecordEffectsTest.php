<?php

use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\EventType;
use App\Domain\Events\EventTypes;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\Schema\Field;
use App\Domain\People\Events\PersonNamed;
use Tests\Support\Events\LinkedTestEvent;
use Tests\TestCase;

uses(TestCase::class);

/*
 * Které záznamy typ události mění (#2384). Podle toho paměť nástrojů pozná, že výsledek z dřívějšího tahu zastaral
 * a není oporou částky (`SnapshotVersions`, `docs/architektura/assistant-core.md`, „Jak se pozná změna“). Rozhodnutí
 * nese typ sám ({@see ChangesLinkedRecord}, {@see LeavesRecordUnchanged}). Typ bez značky mění jen vlastní záznam;
 * nese-li přitom ID jiného záznamu, mohla se značka zapomenout, proto je tu o každém takovém poli zapsané rozhodnutí.
 * Typ bez ID v payloadu navázaný záznam jmenovat nemůže a řádek nepotřebuje. Značky jsou tu vypsané podruhé, aby
 * jejich přidání i odebrání bylo vidět v diffu. Test je v Arch, protože ta běží v CI u každého PR s testy api.
 */

/** Typy, jejichž událost stav žádného záznamu nemění ({@see LeavesRecordUnchanged}). */
const EVENTS_CHANGING_NOTHING = [
    'appointment.hold_expiring',
    'document.opened',
    'document.pdf_render_failed',
    'document.pdf_rendered',
    'handover_protocol.pdf_render_failed',
    'handover_protocol.pdf_rendered',
    'paper.pdf_render_failed',
    'paper.pdf_rendered',
    'portal_link.issued',
    'proposal.reminded',
    'proposal.signature_requested',
    'quote.opened',
    'quote.pdf_render_failed',
    'quote.pdf_rendered',
];

/** Typy, které mění i navázaný záznam, a pole s jeho ID ({@see ChangesLinkedRecord}). */
const EVENTS_CHANGING_LINKED_RECORD = [
    'document.assigned_to_job' => ['job_id'],
    'document.draft_created' => ['job_id'],
    'document.draft_deleted' => ['job_id'],
    'document.draft_revised' => ['job_id'],
    'document.issued' => ['original_document_id', 'job_id'],
    'memory.remembered' => ['supersedes_id'],
    'payment.recorded' => ['document_id'],
    'payment.reversed' => ['document_id'],
];

/**
 * TODO(#2384): typy, které navázaný záznam mění, ale zatím se nehlídá: značku nemají, takže jeho dřívější čtení touhle
 * událostí nezastará. Značka je změna chování a rozhodne se zvlášť; pak se řádek přesune mezi navázané.
 */
const EVENTS_NOT_WATCHED_YET = [
    // Čtení zakázky nese větu stavu podle toho, na koho termín čeká (`JobFacts`).
    'appointment.agreed' => ['job_id'],
    'appointment.cancelled' => ['job_id'],
    'appointment.ended' => ['job_id'],
    'appointment.released' => ['job_id'],
    'appointment.requested' => ['job_id'],
    'appointment.unconfirmed' => ['job_id'],
    // Sloučení změní i sloučeného člověka, událost má jen výsledný (`MergePersons`).
    'person.merged' => ['from_person_id'],
    // Čtení zakázky nese, jestli a odkdy nabídka čeká na zákazníka (`JobFacts`).
    'quote.accepted' => ['job_id'],
    'quote.declined' => ['job_id'],
    'quote.sent' => ['job_id'],
    'quote.withdrawn' => ['job_id'],
];

/** Pole s ID u typů bez značky, která změněný záznam nejmenují: událost na něj jen odkazuje. */
const EVENT_REFERENCES_ONLY = [
    'appointment.agreed' => ['superseded_appointment_id'],
    'appointment.hold_extended' => ['job_id'],
    'appointment.requested' => ['worker_user_id', 'replaces_appointment_id', 'collides_with_appointment_id'],
    'assistant.cue_recorded' => ['target_id'],
    'assistant.cue_updated' => ['target_id', 'turn_id', 'merged_into'],
    'assistant.decision_recorded' => ['target_id'],
    'assistant_step.recorded' => ['proposal_id', 'action_invocation_id'],
    'assistant_step.result_changed' => ['proposal_id'],
    'attachment.added' => ['message_id', 'file_id', 'job_id'],
    'attachment.removed' => ['message_id', 'file_id', 'job_id'],
    'calendar.absence_recorded' => ['membership_id'],
    'calendar.busy_time_recorded' => ['membership_id'],
    'calendar.entry_cancelled' => ['membership_id'],
    'calendar.member_working_hours_changed' => ['membership_id'],
    'company.bank_account_added' => ['bank_account_id'],
    'company.bank_account_removed' => ['bank_account_id'],
    'company.default_bank_account_changed' => ['bank_account_id'],
    'conversation_entry.added' => ['user_id', 'proposal_id', 'step_id', 'turn_id'],
    'cost.cancelled' => ['job_id', 'file_id'],
    'cost.clarified' => ['job_id'],
    'cost.corrected' => ['previous_job_id', 'job_id'],
    'cost.receipt_amount_corrected' => ['file_id'],
    'cost.receipt_attached' => ['file_id'],
    'cost.receipt_detached' => ['file_id'],
    'cost.receipt_lines_recorded' => ['file_id', 'line_ids'],
    'cost.recorded' => ['job_id', 'file_id'],
    'cost.restored' => ['job_id', 'file_id'],
    'file.conversion_failed' => ['job_id'],
    'file.deleted' => ['job_id'],
    'file.scanned' => ['object_id', 'job_id'],
    'file.stored' => ['job_id'],
    'handover_protocol.discarded' => ['job_id'],
    'handover_protocol.drafted' => ['job_id'],
    'handover_protocol.edited' => ['job_id'],
    'handover_protocol.signed' => ['job_id', 'signature_file_id'],
    'job.contact_added' => ['person_id'],
    'job.contact_removed' => ['person_id'],
    'job.created' => ['customer_person_id'],
    'job.customer_changed' => ['previous_customer_person_id', 'customer_person_id'],
    'member.accepted' => ['user_id'],
    'member.added' => ['user_id'],
    'paper.created' => ['job_id', 'person_id'],
    'paper.discarded' => ['job_id', 'person_id'],
    'paper.edited' => ['job_id', 'person_id'],
    'person.identifier_added' => ['identifier_id'],
    'person.identifier_complained' => ['identifier_id'],
    'person.identifier_removed' => ['identifier_id'],
    'portal_link.revoked' => ['job_id', 'person_id'],
    'proposal.answered' => ['answered_by'],
    'proposal.raised' => ['subject_id', 'turn_id'],
    'proposal.settled' => ['subject_id', 'step_id'],
    'quote.accepted' => ['revision_id'],
    'quote.created' => ['job_id', 'revision_id'],
    'quote.declined' => ['revision_id'],
    'quote.draft_deleted' => ['job_id', 'revision_id'],
    'quote.edit_discarded' => ['job_id', 'revision_id'],
    'quote.edited' => ['job_id', 'revision_id'],
    'quote.sent' => ['revision_id'],
    'quote.withdrawn' => ['revision_id'],
    'room.assigned' => ['target_room_id', 'person_id'],
    'room.message_held' => ['room_id'],
    'room.message_queued' => ['room_id', 'person_id'],
    'room.message_received' => ['room_id'],
    'room.message_screened' => ['room_id'],
    'room.message_status_changed' => ['room_id'],
    'room.resend_blocked' => ['room_id', 'proposal_id'],
    'room.unassigned' => ['target_room_id', 'person_id', 'reopened_input_ids', 'turn_input_ids', 'unanswered_input_ids', 'message_ids'],
    'rule.agreed' => ['rule_version_id', 'supersedes_id'],
    'rule.ended' => ['rule_version_id'],
];

/**
 * Pole payloadu s ID (i se seznamem ID).
 *
 * @return list<string>
 */
function eventIdFields(EventType $type): array
{
    return array_keys(array_filter($type->payload(), fn (Field $field): bool => $field->reference));
}

/**
 * Typy bez značky, které nesou ID, a jejich pole seřazená podle jména.
 *
 * @param  list<EventType>  $types
 * @return array<string, list<string>>
 */
function unmarkedEventIdFields(array $types): array
{
    $fields = [];
    foreach ($types as $type) {
        if (! $type instanceof LeavesRecordUnchanged && ! $type instanceof ChangesLinkedRecord) {
            $fields[$type->name()] = eventIdFields($type);
            sort($fields[$type->name()]);
        }
    }
    ksort($fields);

    return array_filter($fields);
}

/**
 * Zapsaná rozhodnutí o typech bez značky ve stejném tvaru jako {@see unmarkedEventIdFields()}.
 *
 * @return array<string, list<string>>
 */
function decidedEventIdFields(): array
{
    $fields = array_merge_recursive(EVENTS_NOT_WATCHED_YET, EVENT_REFERENCES_ONLY);
    foreach (array_keys($fields) as $name) {
        sort($fields[$name]);
    }
    ksort($fields);

    return $fields;
}

test('o každém poli s ID u typu bez značky je rozhodnuto, jestli jmenuje změněný záznam', function () {
    expect(unmarkedEventIdFields(app(EventTypes::class)->all()))->toBe(decidedEventIdFields(), 'Rozhodni o poli s ID: mění-li událost i ten záznam, dostane typ ChangesLinkedRecord; nemění-li stav žádného záznamu, LeavesRecordUnchanged; jinak zapiš pole do EVENT_REFERENCES_ONLY v tomhle souboru.');
});

test('značky typů odpovídají zapsanému rozhodnutí', function () {
    $nothing = [];
    $linked = [];
    foreach (app(EventTypes::class)->all() as $type) {
        if ($type instanceof LeavesRecordUnchanged) {
            $nothing[] = $type->name();
        }
        if ($type instanceof ChangesLinkedRecord) {
            $linked[$type->name()] = $type->linkedRecords();
        }
    }
    sort($nothing);
    ksort($linked);

    expect($nothing)->toBe(EVENTS_CHANGING_NOTHING)
        ->and($linked)->toBe(EVENTS_CHANGING_LINKED_RECORD);
});

test('pole navázaného záznamu je v payloadu a nese jedno ID, jinak by se změna nikdy nenašla', function () {
    foreach (app(EventTypes::class)->all() as $type) {
        foreach ($type instanceof ChangesLinkedRecord ? $type->linkedRecords() : [] as $field) {
            expect(eventIdFields($type))->toContain($field)
                ->and($type->payload()[$field]->accepts('019b5a3c-0000-7000-8000-000000000000'))->toBeTrue("{$type->name()}: pole {$field} nenese jedno ID.");
        }
    }
});

it('nový typ s ID a bez značky rozhodnutí potřebuje, typ bez ID ne', function () {
    expect(unmarkedEventIdFields([new LinkedTestEvent, new PersonNamed]))->toBe(['test.linked' => ['job_id']])
        ->and(decidedEventIdFields())->not->toHaveKey('test.linked');
});
