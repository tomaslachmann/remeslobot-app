<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\SchemaValidator;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Proposals\Types\Question\QuestionType;
use Tests\Support\Proposals;

/*
 * Tvar obsahu návrhu je v modulu druhu a obsahu otázky (#558): kontrakt ho převezme, takže nový
 * modul s registrací se v kontraktu objeví sám. Seznam polí bere validace ze schématu modulu
 * (`PayloadSchema::only`), takže pole mimo schéma nepustí. Vzorový obsah každého modulu musí
 * projít validací i schématem a nést všechna jeho pole; povinné pole chce i validace, nepovinné ne.
 */

beforeEach(fn () => Proposals::registerTestModules());

/** Schéma objektu JSON, jaké dá modulu ověření obsahu (kontrakt dá odkaz na sdílené schéma). */
const ANY_OBJECT = '{"type": "object"}';

/**
 * Vzorový obsah každého druhu a obsahu otázky, se všemi poli, která schéma modulu zná.
 *
 * @return array<string, array{string, array<string, mixed>}>
 */
function payloadSamples(): array
{
    $id = '00000000-0000-4000-8000-000000000001';

    return [
        'notice' => ['notice', ['text' => 'Novák zaplatil.', 'customer_input_id' => $id, 'job_id' => $id]],
        'approval' => ['approval', ['text' => 'Poslat Novákovi odpověď?', 'command' => ['type' => 'test_command', 'input' => ['fail' => false], 'asked_despite_agreement' => true]]],
        'poll' => ['poll', ['scale' => 5]],
        'text' => ['question', ['kind' => 'text', 'text' => 'Kdy můžeš?', 'options' => ['zítra', 'v pátek'], 'topic_kind' => 'discount', 'requested_discount_bp' => 1000, 'requested_discount_amount' => null, 'quote_id' => $id, 'quote_revision_id' => $id]],
        'customer_note' => ['question', ['kind' => 'customer_note', 'text' => 'Poznámka.', 'about_money' => true]],
        'weekend_reminders' => ['question', ['kind' => 'weekend_reminders']],
        'access_offer' => ['question', ['kind' => 'access_offer', 'access' => 'calendar', 'text' => 'Termíny pak domluvím jen do volna.',
            'sees' => 'Uvidím jen, kdy máš v kalendáři telefonu obsazeno. Názvy, místa ani popisy událostí neuvidím.']],
        'phone_contact' => ['question', ['kind' => 'phone_contact', 'phone' => '+420777123456']],
        'contact_job' => ['question', ['kind' => 'contact_job', 'text' => 'Jana Nováková píše: „Kdy přijedete?“ Které zakázky se to týká?', 'question' => 'Jana Nováková píše. Které zakázky se to týká?', 'message_id' => $id, 'contact_person_id' => $id, 'jobs' => [['job_id' => $id, 'customer_id' => $id, 'label' => 'Koupelna Novák']]]],
        'learning' => ['question', ['kind' => 'learning', 'change' => 'Příště řeknu, že malování neděláme.', 'rule_kind' => 'free', 'sentence' => 'Malování neděláme.', 'scopes' => [['scope_type' => 'person', 'scope_id' => $id, 'label' => 'Jan Novák']], 'evidence' => ["proposals/{$id}"], 'replaces' => ['rule_id' => $id, 'sentence' => 'Malování děláme.']]],
        'initiated_limit' => ['question', ['kind' => 'initiated_limit', 'local_date' => '2026-11-09', 'limit' => 3, 'withdrawal' => ['message_id' => $id, 'attempt' => 1]]],
        'handoff' => ['question', [
            'kind' => 'handoff', 'reason' => 'not_started', 'after_input_id' => null, 'last_input_id' => $id,
            'pending_tools' => [['reply_seq' => 1, 'tool_index' => 0, 'tool_name' => 'get_day_schedule']], 'customer_notified' => false,
            'topic_kind' => 'discount', 'requested_discount_bp' => null, 'requested_discount_amount' => 50000, 'quote_id' => $id, 'quote_revision_id' => $id,
            'done_writes' => ['Náklad je zapsaný: 2 000 Kč (cesta k Novákovi).'], 'waiting_cards' => [$id],
            'payment' => ['invoice' => ['document_id' => $id, 'number' => '2026000015', 'outstanding' => 1240000, 'currency' => 'CZK']],
            'discount_options' => [['discount_bp' => 2000, 'payable' => 560000, 'currency' => 'CZK', 'tax_note' => 's DPH'], ['discount_amount' => 50000, 'payable' => 650000, 'currency' => 'CZK', 'tax_note' => 's DPH'], ['discount_bp' => 0, 'payable' => 700000, 'currency' => 'CZK', 'tax_note' => 's DPH']],
        ]],
        'appointment_request' => ['question', ['kind' => 'appointment_request', 'appointment_id' => $id, 'version' => 1]],
        'appointment_time' => ['question', ['kind' => 'appointment_time', 'appointment_id' => $id, 'version' => 1, 'parts' => [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']], 'held_parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']], 'misses_travel' => true]],
        'appointment_unconfirmed' => ['question', ['kind' => 'appointment_unconfirmed', 'appointment_id' => $id, 'version' => 1]],
        'collision_resolution' => ['question', Proposals::collisionResolution($id, '00000000-0000-4000-8000-000000000002')],
        'test_yes_no' => ['question', ['kind' => 'test_yes_no', 'text' => 'Platí?']],
    ];
}

/** Ověří obsah modulem druhu `$type` jako při vzniku návrhu v místnosti. */
function validatePayload(string $type, array $payload): void
{
    app(ProposalTypes::class)->get($type)->validate($payload, new SubjectRef('room', '00000000-0000-4000-8000-000000000009'));
}

/**
 * Schéma obsahu, kterému vzor odpovídá: u otázky varianta jeho `kind`.
 *
 * @param  array<string, mixed>  $payload
 * @return array{properties: array<string, mixed>, required: list<string>}
 */
function payloadVariant(string $type, array $payload): array
{
    $schema = json_decode(app(ProposalTypes::class)->get($type)->payloadSchema(ANY_OBJECT), true, flags: JSON_THROW_ON_ERROR);
    $variants = array_values(array_filter($schema['oneOf'] ?? [$schema], fn (array $variant) => in_array($payload['kind'] ?? null, $variant['properties']['kind']['enum'] ?? [null], true)));

    return $variants[0] ?? throw new LogicException("Schéma druhu {$type} nemá variantu pro vzor.");
}

it('nový druh i obsah otázky se v kontraktu objeví sám, s tvarem z modulu', function () {
    $path = tempnam(sys_get_temp_dir(), 'openapi');
    $this->artisan('scramble:export', ['--path' => $path, '--routes' => 'companies.proposals.index'])->assertSuccessful();
    $schemas = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['components']['schemas'];
    unlink($path);
    $questions = $schemas['OpenQuestionProposal']['allOf'][1]['properties']['payload']['oneOf'];

    expect(array_keys($schemas['OpenProposal']['discriminator']['mapping']))->toBe(app(ProposalTypes::class)->names())
        ->and($schemas['OpenPollProposal']['allOf'][1]['properties']['payload'])->toBe(['type' => 'object', 'properties' => ['scale' => ['type' => ['integer', 'string']]], 'required' => ['scale'], 'additionalProperties' => false])
        ->and(array_merge(...array_map(fn (array $question) => $question['properties']['kind']['enum'], $questions)))->toEqualCanonicalizing(app(QuestionContents::class)->names());
});

it('každý druh a obsah otázky z registru má vzorový obsah', function () {
    $samples = payloadSamples();

    expect(array_values(array_unique(array_column($samples, 0))))->toEqualCanonicalizing(app(ProposalTypes::class)->names())
        ->and(array_keys(array_filter($samples, fn (array $sample) => $sample[0] === QuestionType::NAME)))->toEqualCanonicalizing(app(QuestionContents::class)->names());
});

it('vzorový obsah projde validací i schématem modulu a nese všechna pole schématu', function (string $type, array $payload) {
    validatePayload($type, $payload);
    $schema = app(ProposalTypes::class)->get($type)->payloadSchema(ANY_OBJECT);

    expect(SchemaValidator::violations($schema, json_encode($payload, JSON_THROW_ON_ERROR)))->toBe([])
        ->and(array_keys($payload))->toEqualCanonicalizing(array_keys(payloadVariant($type, $payload)['properties']));
})->with(payloadSamples());

it('povinné pole schématu chce i validace a nepovinné ne', function (string $type, array $payload) {
    $variant = payloadVariant($type, $payload);

    foreach (array_keys($variant['properties']) as $field) {
        $without = array_diff_key($payload, [$field => true]);
        $validate = fn () => validatePayload($type, $without);

        if (in_array($field, $variant['required'], true)) {
            expect($validate)->toThrow(Rejection::class);
        } else {
            expect($validate)->not->toThrow(Rejection::class);
        }
    }
})->with(payloadSamples());

it('pole navíc odmítne validace i schéma modulu', function (string $type, array $payload) {
    $extra = [...$payload, 'unknown_field' => 1];

    expect(fn () => validatePayload($type, $extra))->toThrow(Rejection::class)
        ->and(SchemaValidator::violations(app(ProposalTypes::class)->get($type)->payloadSchema(ANY_OBJECT), json_encode($extra, JSON_THROW_ON_ERROR)))->not->toBe([]);
})->with(payloadSamples());
