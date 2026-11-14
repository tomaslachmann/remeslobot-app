<?php

use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Assistant\PhonePoc\PhoneCalls;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Config;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

/*
 * Spike #1006 (dočasné): hovor, ve kterém přemýšlí model hlasové vrstvy a naše nástroje volá přes
 * interní endpointy. Deník tahu píše vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Podlahy Novák');
    app()->instance('env', 'local');
    Config::set('phone_poc.company_id', $this->company->id);
});

/** @return list<RoomMessage> */
function phoneMessages(string $companyId): array
{
    return CompanyContext::run($companyId, fn () => RoomMessage::query()->orderBy('created_at')->orderBy('id')->get()->all());
}

it('hovor zapíše promluvy a věty do místnosti volajícího a nástroj pustí pod bránou', function () {
    $opened = $this->postJson('/api/internal/phone/calls', ['call_id' => 'call-1', 'from' => '420731000111'])->assertOk();

    expect($opened->json('instructions'))->toContain('Podlahy Novák')
        ->and($opened->json('opening'))->toContain('AI asistent')
        ->and($opened->json('handoff'))->toBe('Tohle vám řekne řemeslník sám, napíšu mu to.')
        ->and(array_column($opened->json('tools'), 'name'))->toContain('create_enquiry')->not->toContain('reply_customer');

    $this->postJson('/api/internal/phone/calls/call-1/utterances', ['seq' => 1, 'text' => 'Dobrý den, chtěl bych položit podlahu.'])->assertOk();
    $tool = $this->postJson('/api/internal/phone/calls/call-1/tools/create_enquiry', ['tool_call_id' => 'c1', 'input' => ['title' => 'Pokládka podlahy']])->assertOk();
    $refused = $this->postJson('/api/internal/phone/calls/call-1/tools/reply_customer', ['tool_call_id' => 'c2', 'input' => []])->assertOk();
    $invalid = $this->postJson('/api/internal/phone/calls/call-1/tools/list_free_slots', ['tool_call_id' => 'c3', 'input' => []])->assertOk();
    $this->postJson('/api/internal/phone/calls/call-1/sentences', ['seq' => 2, 'text' => 'Dobře, zapsala jsem to.'])->assertOk();
    $handoff = $this->postJson('/api/internal/phone/calls/call-1/handoff')->assertOk();
    $again = $this->postJson('/api/internal/phone/calls/call-1/handoff')->assertOk();
    $this->postJson('/api/internal/phone/calls/call-1/end')->assertOk();

    expect($handoff->json('proposal_id'))->toBeString()->toBe($again->json('proposal_id'));
    expect($tool->json('is_error'))->toBeFalse()
        ->and($tool->json('decision'))->toBe('execute')
        ->and($refused->json('is_error'))->toBeTrue()
        ->and($invalid->json('decision'))->toBe('reject');

    $messages = phoneMessages($this->company->id);
    $turns = CompanyContext::run($this->company->id, fn () => TurnRecord::query()->get());
    $steps = CompanyContext::run($this->company->id, fn () => TurnStepRecord::query()->orderBy('seq')->pluck('tool_name')->all());

    expect(array_map(fn (RoomMessage $message) => [$message->direction, $message->channel, $message->body], $messages))->toBe([
        [MessageDirection::Inbound, 'phone', PhoneCalls::CALL_STARTED],
        [MessageDirection::Inbound, 'phone', 'Dobrý den, chtěl bych položit podlahu.'],
        [MessageDirection::Outbound, 'phone', 'Dobře, zapsala jsem to.'],
    ])
        ->and($messages[2]->status)->toBe(OutboundStatus::Sent)
        ->and($turns)->toHaveCount(2)
        ->and($turns->pluck('state')->unique()->all())->toBe([TurnState::Done])
        // Rozhodnutí brány a výsledek ke každému volání, poslední krok je návrh předání.
        ->and($steps)->toBe(['create_enquiry', 'create_enquiry', 'list_free_slots', 'list_free_slots', null]);
});

it('mimo místní prostředí a bez firmy v konfiguraci endpointy nejsou', function () {
    Config::set('phone_poc.company_id', null);
    $this->postJson('/api/internal/phone/calls', ['call_id' => 'call-2', 'from' => '420731000111'])->assertNotFound();

    Config::set('phone_poc.company_id', $this->company->id);
    app()->instance('env', 'production');
    $this->postJson('/api/internal/phone/calls', ['call_id' => 'call-2', 'from' => '420731000111'])->assertNotFound();
});
