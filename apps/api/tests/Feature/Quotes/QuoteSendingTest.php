<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Quote;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Signatures\DeviceKey;

/*
 * Odeslání nabídky (#273): vždy s podpisem zařízení, povolení oblasti ho nenahradí (zakladatel 21. 11. 2026:
 * „Podpis vždy (Recommended)“). Odmítnutou nebo prošlou nabídku jde upravit a poslat znovu jako novou verzi
 * („Smí, nová verze (Recommended)“); schválenou ne, to hlídá `QuoteRevisionsTest`.
 */

it('odeslání chce podpis zařízení vždy, povolení oblasti ho nenahradí', function () {
    expect(new SendQuote((string) Str::uuid7(), 1))->toBeInstanceOf(RequiresSignature::class)
        ->not->toBeInstanceOf(GrantReplacesSignature::class);
});

it('bez platného podpisu nabídka neodejde a nic se nezmění', function (?string $signature) {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);

    $result = Quotes::run($company, new SendQuote($id, 1), signature: $signature);

    expect($result->outcome)->toBe(Outcome::RejectedSignature)
        ->and(Quotes::revision($company, $id)->sent_at)->toBeNull()
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::DRAFT)
        ->and(Quotes::load($company, $id)->version)->toBe(1)
        ->and(CompanyActions::events($company, 'quote.sent'))->toBe([]);
})->with(['bez podpisu' => [null], 'neplatný podpis' => ['forged']]);

it('řemeslník se skutečným klíčem nabídku odešle; podpis jiné nabídky, verze nebo firmy neplatí', function () {
    $company = Companies::create('Hájek');
    $user = Proposals::tradesman($company);
    $actor = Actor::tradesman($company->id, $user);
    $key = DeviceKey::registeredFor($user);
    $id = Quotes::create($company);
    $other = Quotes::create($company, '777123457');
    $send = fn (SendQuote $signed, SendQuote $action) => app(Actions::class)->run($actor, $action, signature: $key->sign($signed->signedMessage($actor)));

    expect($send(new SendQuote($other, 1), new SendQuote($id, 1))->outcome)->toBe(Outcome::RejectedSignature)
        ->and($send(new SendQuote($id, 2), new SendQuote($id, 1))->outcome)->toBe(Outcome::RejectedSignature)
        ->and(app(Actions::class)->run($actor, new SendQuote($id, 1), signature: $key->sign((new SendQuote($id, 1))->signedMessage(Actor::tradesman((string) Str::uuid7(), $user))))->outcome)
        ->toBe(Outcome::RejectedSignature)
        ->and($send(new SendQuote($id, 1), new SendQuote($id, 1))->outcome)->toBe(Outcome::Ok)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
});

it('odeslanou verzi nejde odeslat podruhé', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    Quotes::run($company, new SendQuote($id, 1));
    $sentAt = Quotes::revision($company, $id)->sent_at;

    $again = Quotes::run($company, new SendQuote($id, 2));

    expect($again->outcome)->toBe(Outcome::Rejected)->and($again->data['code'])->toBe('quote_already_sent')
        ->and(Quotes::revision($company, $id)->sent_at)->toEqual($sentAt)
        ->and(Quotes::load($company, $id)->version)->toBe(2)
        ->and(CompanyActions::events($company, 'quote.sent'))->toHaveCount(1);
});

it('odmítnutou i prošlou nabídku jde upravit a poslat znovu jako novou verzi', function (string $state) {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    Quotes::run($company, new SendQuote($id, 1));
    CompanyActions::run($company, new RunStatement('update quotes set state = ? where id = ?', [$state, $id]));

    $edit = Quotes::run($company, new EditQuote($id, 2, Quotes::content('Nová platnost')));
    $stateAfterEdit = Quotes::load($company, $id)->state;
    $send = Quotes::run($company, new SendQuote($id, 3));

    expect($edit->outcome)->toBe(Outcome::Ok)->and($edit->data['revision_no'])->toBe(2)
        // Rozpracovaná úprava stav nemění, zákazník dál vidí odeslanou verzi 1.
        ->and($stateAfterEdit)->toBe($state)
        ->and($send->outcome)->toBe(Outcome::Ok)->and($send->data['revision_no'])->toBe(2)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::SENT)
        ->and(Quotes::revision($company, $id)->sent_at)->not->toBeNull();
})->with([Quote::DECLINED, Quote::EXPIRED]);

it('schválenou nabídku s rozpracovaným konceptem nejde odeslat', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    Quotes::run($company, new SendQuote($id, 1));
    Quotes::run($company, new EditQuote($id, 2, Quotes::content('Rozpracovaná úprava')));
    CompanyActions::run($company, new RunStatement('update quotes set state = ? where id = ?', [Quote::ACCEPTED, $id]));

    $send = Quotes::run($company, new SendQuote($id, 3));

    expect($send->outcome)->toBe(Outcome::Rejected)->and($send->data['code'])->toBe('quote_closed')
        ->and(Quotes::revision($company, $id)->revision_no)->toBe(2)
        ->and(Quotes::revision($company, $id)->sent_at)->toBeNull()
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::ACCEPTED);
});
