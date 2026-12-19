<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Events\CueSubject;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rules;

/*
 * Co Bára ještě nemá od řemeslníka (#1647, story Zaškolení Báry #75): tah řemeslníka dostane v `known_so_far` za údaji firmy
 * i ano/ne a počty o tom, co ji řemeslník ještě nenaučil. Žádný seznam otázek a žádné adresy ani jména; na chybějící
 * se Bára doptá sama podle briefingu. Obor a region nese prompt jinde (`companyBrief`).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | nová firma bez dvojice, oslovení, místa, zařízení, dohod | `assistant_pair`, `salutation`, `home_base`, `push_token`, `template_agreements` false, `free_agreements` 0 |
 * | firma s kalendářem / bez kalendáře (pracovní doba) | `working_hours: true` / `false` v promptu tahu řemeslníka |
 * | vybraná dvojice, oslovení, výchozí místo, zařízení s push tokenem | všechno true; adresa ani oslovení v promptu nejsou |
 * | zařízení bez push tokenu | `push_token: false` |
 * | zařízení jiného člena | `push_token` ho nevidí |
 * | volná dohoda pro celou firmu, volná dohoda jen pro člověka, dohoda z šablony oboru | `free_agreements` počítá jen firemní volné, `template_agreements` je true jen s původem z šablony |
 * | složka firmy (porada) | nese údaje firmy (`assistant_pair`, `working_hours`, dohody), ale ne údaje o členovi |
 */

/* TODO(#746): eval, že se Bára zeptá na pracovní dobu před domluvou termínu a na nastavené se neptá. */

uses(CleanDatabase::class);

/** `known_so_far` z vrstvy 5 promptu tahu řemeslníka. */
function untaughtKnown(Prompt $prompt): array
{
    $line = strtok(strstr($prompt->system, '{"known_so_far":') ?: '', "\n");

    return json_decode((string) $line, true, flags: JSON_THROW_ON_ERROR)['known_so_far'];
}

function untaughtAsk(Appointments $scene): array
{
    return untaughtKnown(TradesmanTurns::ask($scene, 'Domluv mi schůzku.', [Reply::withText('Kdy ti to vyhovuje?')])->prompts()[0]);
}

function untaughtDevice(string $userId, ?string $token): void
{
    DB::connection(Connections::OWNER)->table('devices')->insert(['id' => (string) Str::uuid7(), 'user_id' => $userId, 'platform' => 'ios', 'push_token' => $token, 'created_at' => now(), 'updated_at' => now()]);
}

it('nová firma s kalendářem: kromě pracovní doby Bára nemá nic z toho, co ji řemeslník ještě nenaučil', function () {
    $scene = Appointments::scene();

    expect(untaughtAsk($scene))->toMatchArray([
        'assistant_pair' => false, 'salutation' => false, 'home_base' => false, 'push_token' => false,
        'template_agreements' => false, 'free_agreements' => 0, 'working_hours' => true,
    ]);
});

it('vybraná dvojice, oslovení, výchozí místo a zařízení s tokenem: Bára je má, ale adresu a oslovení v promptu nemá', function () {
    $scene = Appointments::scene();
    DB::connection(Connections::OWNER)->table('companies')->where('id', $scene->company->id)->update(['assistant_voice' => 'eva']);
    DB::connection(Connections::OWNER)->table('memberships')->where('company_id', $scene->company->id)->where('user_id', $scene->workerId)
        ->update(['salutation' => 'Pepo', 'home_base_address' => 'Vinohradská 12, Praha']);
    untaughtDevice($scene->workerId, 'apns-1');

    $prompt = TradesmanTurns::ask($scene, 'Domluv mi schůzku.', [Reply::withText('Kdy ti to vyhovuje?')])->prompts()[0];

    expect(untaughtKnown($prompt))->toMatchArray(['assistant_pair' => true, 'salutation' => true, 'home_base' => true, 'push_token' => true])
        ->and(strstr($prompt->system, '{"known_so_far":') ?: '')->not->toContain('Vinohradská')->not->toContain('Pepo');
});

it('zařízení bez push tokenu a zařízení jiného člena token nedodají', function () {
    $scene = Appointments::scene();
    untaughtDevice($scene->workerId, null);
    untaughtDevice(Companies::user()->id, 'apns-other');

    expect(untaughtAsk($scene)['push_token'])->toBeFalse();
});

it('porada ve složce firmy dostane údaje firmy, ale žádné údaje o členovi', function () {
    $scene = Appointments::scene();

    $known = Dossiers::of($scene->company, CueSubject::COMPANY, $scene->company->id)['who']['known_so_far'];

    expect($known)->toMatchArray(['assistant_pair' => false, 'working_hours' => true, 'free_agreements' => 0, 'template_agreements' => false])
        ->and($known)->not->toHaveKeys(['salutation', 'home_base', 'push_token']);
});

it('volné dohody firmy se počítají, dohoda z šablony oboru se pozná podle původu', function () {
    $scene = Appointments::scene();
    Rules::agree($scene->company, 'free', 'company', null, 'Před výjezdem chci znát patro a přístup k vodě.');
    Rules::agree($scene->company, 'free', 'person', $scene->customerId, 'Tomuto zákazníkovi volej před příjezdem.');

    expect(untaughtAsk($scene))->toMatchArray(['free_agreements' => 1, 'template_agreements' => false]);

    Rules::agree($scene->company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.', origin: 'template');

    expect(untaughtAsk($scene))->toMatchArray(['free_agreements' => 2, 'template_agreements' => true]);
});

it('firma bez pracovní doby: tah řemeslníka vidí working_hours false', function () {
    $scene = Appointments::scene();
    DB::connection(Connections::OWNER)->table('calendar_settings')->where('company_id', $scene->company->id)->delete();

    expect(untaughtAsk($scene)['working_hours'])->toBeFalse();
});
