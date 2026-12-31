<?php

use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\ReceivedMessage;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Karta „Můžu to poslat?“ (#801, zakladatel: „neni tam videt zprava od toho zakaznika“): odpověď
 * zákazníkovi ke schválení nese zprávu, na kterou odpovídá. Odkaz je v obsahu návrhu od jeho vzniku,
 * takže se obsah ani otisk nemění a souhlas funguje jako dřív. Skutečný commit: smazaná zpráva a starší
 * obsah se dají připravit jen pod vlastníkem schématu, ten do obalující transakce testu nevidí.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-11-09 08:15:00');
    ['token' => $this->token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
    $this->person = People::create($this->company, 'Jana Horáková', '+420731000111');
});

/** Zpráva zákazníka daným kanálem; vrátí místnost a zprávu. */
function replyInput(mixed $test, string $channel): ReceivedMessage
{
    return Rooms::receive($test->company, match ($channel) {
        'storefront' => new IncomingMessage('storefront', 'storefront', (string) Str::uuid7(), 'Stihli byste to tenhle týden?', senderPersonId: $test->person),
        default => new IncomingMessage($channel, 'telnyx', (string) Str::uuid7(), 'Stihli byste to tenhle týden?', senderAddress: '+420731000111'),
    });
}

/**
 * Obsah karty z `reply_customer`.
 *
 * @return array<string, mixed>
 */
function replyPayload(?string $replyTo, string $initiatedBy = 'reply'): array
{
    return ['text' => 'Zákazníkovi bych odpověděla takhle. Můžu to poslat?', 'command' => ['type' => 'customer_reply', 'input' => [
        'initiated_by' => $initiatedBy, 'reply' => ['text' => 'V pátek v osm to stihnu.'], 'reply_to_input_id' => $replyTo,
    ]]];
}

/** @return TestResponse<Response> */
function listedReplies(mixed $test): TestResponse
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    return $list;
}

it('odpověď ke schválení nese, kdo, kudy a co napsal; obsah návrhu se nemění', function (string $channel) {
    $input = replyInput($this, $channel);
    $payload = replyPayload($input->messageId);
    Proposals::approval($this->company, (string) $input->roomId, $payload['command']);

    $proposal = listedReplies($this)->json('proposals.0');

    expect($proposal['customer_message'])->toMatchArray(['text' => 'Stihli byste to tenhle týden?', 'truncated' => false, 'channel' => $channel, 'customer' => 'Jana Horáková'])
        ->and($proposal['customer_message'])->toHaveKey('received_at')
        ->and($proposal['payload']['command'])->toEqualCanonicalizing($payload['command']);
})->with(['výloha' => 'storefront', 'SMS' => 'sms']);

it('zpráva na pokyn řemeslníka na nic neodpovídá a pole nemá', function () {
    $input = replyInput($this, 'sms');
    Proposals::approval($this->company, (string) $input->roomId, replyPayload(null, 'tradesman')['command']);

    expect(listedReplies($this)->json('proposals.0'))->not->toHaveKey('customer_message');
});

it('zpráva, kterou už nejde dohledat, v návrhu chybí a výpis nespadne', function () {
    $input = replyInput($this, 'sms');
    Proposals::approval($this->company, (string) $input->roomId, replyPayload($input->messageId)['command']);
    expect(DB::connection(Connections::OWNER)->table('room_messages')->where('id', $input->messageId)->delete())->toBe(1);

    expect(listedReplies($this)->json('proposals.0'))->not->toHaveKey('customer_message');
});

it('příkaz, který na zprávu neodpovídá, pole nemá', function () {
    Proposals::registerTestModules();
    $input = replyInput($this, 'sms');
    Proposals::approval($this->company, (string) $input->roomId, ['type' => 'test_command', 'input' => []]);

    expect(listedReplies($this)->json('proposals.0'))->not->toHaveKey('customer_message');
});

it('starší návrh v obsahu, který dnešní tvar nepřečte, výpis neshodí a souhlas nabízí dál', function () {
    $input = replyInput($this, 'sms');
    $id = Proposals::approval($this->company, (string) $input->roomId, replyPayload($input->messageId)['command']);
    expect(DB::connection(Connections::OWNER)->table('proposals')->where('id', $id)->update(['payload' => json_encode(['text' => 'Poslat?', 'command' => ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply' => ['text' => 'Dobře.'], 'reply_to_input_id' => $input->messageId], 'legacy' => true]], JSON_THROW_ON_ERROR)]))->toBe(1);

    $proposal = $this->withToken($this->token)->getJson("/api/companies/{$this->company->id}/proposals")->assertOk()->json('proposals.0');

    expect($proposal)->not->toHaveKey('customer_message')
        ->and($proposal['answer_options'])->toContain(['decision' => 'approve']);
});

it('souhlas s návrhem, který zprávu ukazuje, projde a otisk zůstane', function () {
    $input = replyInput($this, 'sms');
    $id = Proposals::approval($this->company, (string) $input->roomId, replyPayload($input->messageId)['command']);
    $hash = Proposals::load($this->company, $id)->payload_hash;
    listedReplies($this);

    $this->withToken($this->token)
        ->postJson("/api/companies/{$this->company->id}/proposals/{$id}/answer", ['answer' => ['decision' => 'approve', 'send_at' => 'now']], IdempotencyKey::header())
        ->assertOk();

    expect(Proposals::load($this->company, $id)->payload_hash)->toBe($hash);
});
