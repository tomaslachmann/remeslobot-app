<?php

use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Memories\Events\MemoryRemembered;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Events\LinkedTestEvent;

/*
 * Které záznamy typ události mění (#2384). Podle toho paměť nástrojů pozná, že výsledek z dřívějšího tahu zastaral
 * a není oporou částky (`SnapshotVersions`, `docs/architektura/assistant-core.md`, „Jak se pozná změna“). Rozhodnutí
 * nese typ sám ({@see ChangesLinkedRecord}, {@see LeavesRecordUnchanged}), ale typ bez značky by navázaný záznam
 * potichu nehlídal. Proto je tu rozhodnutí o každém typu ještě jednou, nezávisle na značkách: nový typ bez řádku test
 * shodí a každá změna je vidět v diffu a v review. Test je v Arch, protože ta běží v CI u každého PR s testy api.
 *
 * Tabulka zapisuje stav k 25. 12. 2026, neposuzuje ho: řádek v první skupině znamená „navázaný záznam se nehlídá“.
 */

/**
 * Zapsané rozhodnutí: jméno typu v logu → co jeho událost mění. `own` je záznam, na jehož ID se zapisuje, ostatní jsou
 * pole payloadu s ID navázaného záznamu; prázdný seznam znamená, že nemění nic.
 *
 * @return array<string, list<string>>
 */
function decidedEventEffects(): array
{
    // Mění jen vlastní záznam: typ bez značky.
    $ownRecord = [
        'access_grant.changed',
        'appointment.agreed', 'appointment.cancelled', 'appointment.ended', 'appointment.hold_extended',
        'appointment.released', 'appointment.requested', 'appointment.unconfirmed',
        'assistant.cue_recorded', 'assistant.cue_updated', 'assistant.decision_recorded',
        'assistant_step.recorded', 'assistant_step.result_changed',
        'attachment.added', 'attachment.removed',
        'calendar.absence_recorded', 'calendar.busy_time_recorded', 'calendar.entry_cancelled',
        'calendar.member_working_hours_changed', 'calendar.settings_changed',
        'company.assistant_pair_chosen', 'company.bank_account_added', 'company.bank_account_removed',
        'company.created', 'company.default_bank_account_changed', 'company.details_confirmed',
        'company.phone_region_changed', 'company.price_basis_changed', 'company.reduced_mode_switched',
        'company.renamed', 'company.trade_and_region_changed',
        'contacts.changed',
        'conversation_entry.added',
        'cost.cancelled', 'cost.clarified', 'cost.corrected', 'cost.receipt_amount_corrected',
        'cost.receipt_attached', 'cost.receipt_detached', 'cost.receipt_lines_recorded', 'cost.recorded',
        'cost.restored',
        'file.conversion_failed', 'file.deleted', 'file.scanned', 'file.stored',
        'handover_protocol.discarded', 'handover_protocol.drafted', 'handover_protocol.edited',
        'handover_protocol.signed',
        'job.brief_kept', 'job.contact_added', 'job.contact_removed', 'job.created', 'job.customer_changed',
        'job.renamed', 'job.site_set', 'job.status_changed',
        'member.accepted', 'member.added', 'member.address_changed', 'member.home_base_changed',
        'member.salutation_changed',
        'memory.forgotten',
        'notebook.entry_state_changed',
        'outbound.settings_changed',
        'paper.created', 'paper.discarded', 'paper.edited',
        'person.billing_details_changed', 'person.contact_refusal_changed', 'person.created', 'person.erased',
        'person.identifier_added', 'person.identifier_complained', 'person.identifier_removed', 'person.merged',
        'person.name_forms_recorded', 'person.named', 'person.reply_mode_changed', 'person.role_added',
        'person.role_removed', 'person.unverified_contact_recorded',
        'portal_link.revoked',
        'price_list_item.added', 'price_list_item.confirmed', 'price_list_item.corrected', 'price_list_item.edited',
        'price_list_item.price_changed', 'price_list_item.retired',
        'proposal.answer_relay_requested', 'proposal.answered', 'proposal.cancel_offered',
        'proposal.command_step_executed', 'proposal.raised', 'proposal.settled', 'proposal.withdrawn',
        'quote.accepted', 'quote.created', 'quote.declined', 'quote.draft_deleted', 'quote.edited', 'quote.sent',
        'quote.withdrawn',
        'room.assigned', 'room.message_held', 'room.message_queued', 'room.message_received', 'room.message_screened',
        'room.message_status_changed', 'room.resend_blocked', 'room.unassigned',
        'rule.agreed', 'rule.ended',
        'subscription.arrears_notified', 'subscription.billing_period_chosen', 'subscription.overage_cap_changed',
        'subscription.payment_failed', 'subscription.period_paid', 'subscription.started',
        'template_wording.changed',
    ];
    // Nemění nic, co by Bára četla: technická nebo oznamovací stopa (`LeavesRecordUnchanged`).
    $nothing = [
        'appointment.hold_expiring',
        'document.opened', 'document.pdf_render_failed', 'document.pdf_rendered',
        'handover_protocol.pdf_render_failed', 'handover_protocol.pdf_rendered',
        'paper.pdf_render_failed', 'paper.pdf_rendered',
        'portal_link.issued',
        'proposal.reminded', 'proposal.signature_requested',
        'quote.opened', 'quote.pdf_render_failed', 'quote.pdf_rendered',
    ];
    // Mění vlastní záznam i navázaný, jehož ID nese pole payloadu (`ChangesLinkedRecord`).
    $linkedRecords = [
        'document.assigned_to_job' => ['job_id'],
        'document.draft_created' => ['job_id'],
        'document.draft_deleted' => ['job_id'],
        'document.draft_revised' => ['job_id'],
        'document.issued' => ['original_document_id', 'job_id'],
        'memory.remembered' => ['supersedes_id'],
        'payment.recorded' => ['document_id'],
        'payment.reversed' => ['document_id'],
    ];

    return array_fill_keys($ownRecord, ['own'])
        + array_fill_keys($nothing, [])
        + array_map(fn (array $fields): array => ['own', ...$fields], $linkedRecords);
}

/**
 * Typy událostí mezi třídami `$classes`. Konstruktor se nevolá: některé typy čtou registr, jméno a značky ho nepotřebují.
 *
 * @param  list<string>  $classes
 * @return list<EventType>
 */
function eventTypesAmong(array $classes): array
{
    $types = [];
    foreach ($classes as $class) {
        if (class_exists($class) && is_subclass_of($class, EventType::class) && ! (new ReflectionClass($class))->isAbstract()) {
            $types[] = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        }
    }

    return $types;
}

/**
 * Co typy opravdu říkají svými značkami, ve stejném tvaru jako {@see decidedEventEffects()}.
 *
 * @param  list<EventType>  $types
 * @return array<string, list<string>>
 */
function declaredEventEffects(array $types): array
{
    $effects = [];
    foreach ($types as $type) {
        $effects[$type->name()] = [
            ...($type instanceof LeavesRecordUnchanged ? [] : ['own']),
            ...($type instanceof ChangesLinkedRecord ? $type->linkedRecords() : []),
        ];
    }

    return $effects;
}

/**
 * Jména typů, o kterých v tabulce není rozhodnuto.
 *
 * @param  list<EventType>  $types
 * @return list<string>
 */
function undecidedEventTypes(array $types): array
{
    return array_keys(array_diff_key(declaredEventEffects($types), decidedEventEffects()));
}

test('o každém typu události je rozhodnuto, které záznamy mění', function () {
    expect(undecidedEventTypes(eventTypesAmong(PhpFiles::classesUnder('app'))))->toBe([], 'Nový typ události: rozhodni, které záznamy mění (mění-li i navázaný záznam, který Bára čte, dostane ChangesLinkedRecord; nemění-li nic, LeavesRecordUnchanged), a zapiš ho do tabulky v tomhle souboru.');
});

test('značky typů odpovídají zapsanému rozhodnutí', function () {
    $declared = declaredEventEffects(eventTypesAmong(PhpFiles::classesUnder('app')));
    $decided = decidedEventEffects();
    ksort($declared);
    ksort($decided);

    expect(array_intersect_key($declared, $decided))->toBe($decided);
});

test('pole navázaného záznamu je v payloadu a nese ID, jinak by se změna nikdy nenašla', function () {
    $checked = 0;
    foreach (eventTypesAmong(PhpFiles::classesUnder('app')) as $type) {
        foreach ($type instanceof ChangesLinkedRecord ? $type->linkedRecords() : [] as $field) {
            $checked++;
            $schema = $type->payload()[$field] ?? null;
            expect($schema?->reference && $schema->accepts('019b5a3c-0000-7000-8000-000000000000'))->toBeTrue("{$type->name()}: pole {$field} v payloadu není ID záznamu.");
        }
    }

    expect($checked)->toBeGreaterThan(0);
});

it('typ, o kterém nikdo nerozhodl, ohlásí, i když značku nemá; rozhodnutý ne', function () {
    expect(undecidedEventTypes(eventTypesAmong([LinkedTestEvent::class, MemoryRemembered::class])))->toBe(['test.linked']);
});
