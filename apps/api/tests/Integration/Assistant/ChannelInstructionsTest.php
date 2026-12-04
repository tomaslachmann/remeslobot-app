<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Customer\Channels\ChannelInstructionsRegistry;
use App\Domain\Assistant\Modes\Customer\Channels\Sms\SmsInstructions;
use App\Domain\Company\Company;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\Storefront\StorefrontMessages;
use App\Domain\Rooms\IncomingMessage;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Pokyny kanálu odpovědi (#1036): tah zákazníka, jehož odpověď půjde SMS, dostane pokyny SMS (prostý text,
 * krátce) za sdíleným cachovaným prefixem; výloha a e-mail pokyny nemají a jejich prompt se nemění. Nástroje,
 * instrukce režimu i ústava jsou pro všechny kanály tytéž. Model je fake: že Bára pokyny poslechne, měří eval
 * (`customer-sms-*`).
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

/** Prompt prvního volání modelu v tahu nad místností `$roomId`; model skončí textem, zákazník dostane šablonu. */
function channelTurnPrompt(Company $company, string $roomId): Prompt
{
    $model = FakeModel::swap([Reply::withText('Zeptám se.'), ...ReplyTurns::forcedFailsFor(AssistantMode::Customer)]);
    Turns::run($company, $roomId);

    return $model->prompts()[0];
}

function smsChannelInstructions(): string
{
    return rtrim((new SmsInstructions)->instructions());
}

/** Všechny segmenty cachovaného prefixu promptu jako jeden text. */
function channelPrefixText(Prompt $prompt): string
{
    return implode("\n", array_map(fn ($segment) => $segment->text, $prompt->stablePrefix));
}

it('tah na příchozí SMS dostane pokyny kanálu SMS před popisem místnosti a mimo cachovaný prefix', function () {
    $company = Companies::create('Hájek podlahy');

    $prompt = channelTurnPrompt($company, (string) Rooms::sms($company, '+420777123456', 'Kdy byste mohli přijet?')->roomId);

    expect($prompt->system)->toContain(smsChannelInstructions())
        ->and((int) strpos($prompt->system, smsChannelInstructions()))->toBeLessThan((int) strpos($prompt->system, 'Místnost, ve které odpovídáš'))
        ->and(channelPrefixText($prompt))->not->toContain(smsChannelInstructions());
});

/** Místnost zákazníka z výlohy s jeho dotazem. */
function channelStorefrontRoom(Company $company): string
{
    return (string) app(StorefrontMessages::class)->receive($company->id, 'relace-1', 'Kdy byste mohli přijet?')->roomId;
}

/** Místnost zákazníka z e-mailu s jeho dotazem. */
function channelEmailRoom(Company $company): string
{
    return (string) Rooms::receive($company, new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Kdy byste mohli přijet?', senderAddress: 'jana@example.cz'))->roomId;
}

it('tah na zprávu z výlohy ani z e-mailu pokyny kanálu nedostane', function (callable $room) {
    $company = Companies::create('Hájek podlahy');

    $prompt = channelTurnPrompt($company, $room($company));

    expect($prompt->system)->not->toContain(smsChannelInstructions())
        ->and(channelPrefixText($prompt))->not->toContain(smsChannelInstructions());
})->with([
    'výloha' => ['channelStorefrontRoom'],
    'e-mail' => ['channelEmailRoom'],
]);

/** Dotaz z portálu od člověka `$authorId` do jeho místnosti; vrátí místnost. */
function channelPortalRoom(Company $company, string $authorId): string
{
    return (string) Rooms::receive($company, new IncomingMessage('portal', 'portal', (string) Str::uuid7(), 'A kdy přijedete?', senderPersonId: $authorId))->roomId;
}

it('dotaz z portálu od autora, který předtím psal SMS, dostane pokyny SMS: odpověď jde SMS', function () {
    $company = Companies::create('Hájek podlahy');
    $sms = Rooms::sms($company, '+420777123456', 'Kdy byste mohli přijet?');

    $room = channelPortalRoom($company, (string) $sms->senderPersonId);

    expect($room)->toBe((string) $sms->roomId)
        ->and(channelTurnPrompt($company, $room)->system)->toContain(smsChannelInstructions());
});

it('dotaz z portálu od autora, který předtím psal e-mailem, pokyny SMS nedostane: odpověď jde e-mailem, ne zálohou portálu', function () {
    $company = Companies::create('Hájek podlahy');
    $email = Rooms::receive($company, new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Kdy byste mohli přijet?', senderAddress: 'jana@example.cz'));

    $room = channelPortalRoom($company, (string) $email->senderPersonId);

    expect($room)->toBe((string) $email->roomId)
        ->and(channelTurnPrompt($company, $room)->system)->not->toContain(smsChannelInstructions());
});

it('tah na SMS má stejné nástroje, instrukce režimu i ústavu jako tah z výlohy, žádný nástroj navíc', function () {
    $company = Companies::create('Hájek podlahy');
    $sms = channelTurnPrompt($company, (string) Rooms::sms($company, '+420777123456', 'Kdy byste mohli přijet?')->roomId);
    $storefront = channelTurnPrompt($company, channelStorefrontRoom($company));

    expect($sms->tools)->not->toBe([])
        ->and(array_map(fn ($tool) => $tool->name, $sms->tools))->toBe(array_map(fn ($tool) => $tool->name, $storefront->tools))
        ->and(Turns::sharedLayers($sms))->toBe(Turns::sharedLayers($storefront))
        ->and($sms->mode)->toBe(AssistantMode::Customer->value);
});

it('pokyny kanálu jsou jen pro kanály z registru kanálů a nic jiného tah podle kanálu nedostane', function () {
    $registry = app(ChannelInstructionsRegistry::class);

    expect($registry->names())->toBe(['sms'])
        ->and(array_diff($registry->names(), app(Channels::class)->names()))->toBe([])
        ->and($registry->for('storefront'))->toBeNull()
        ->and($registry->for(null))->toBeNull()
        ->and($registry->for('sms'))->toBe((new SmsInstructions)->instructions());
});
