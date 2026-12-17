<?php

use App\Domain\Actions\ActorKind;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Page\PortalPage;
use App\Domain\CustomerPortal\Page\PortalQuote;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * „Odmítám“ v portálu (#1542): u nabídky, která čeká na zákazníka, stránka nabídne odmítnutí s potvrzovacím dotazem
 * a nepovinným důvodem. Odmítnutí je jeden krok bez kódu (stačí odkaz, rozhodnutí zakladatele 4. 12. 2026), váže se
 * na verzi, kterou stránka ukázala (`DeclineQuote`), a jeho událost probudí myšlení (#1533).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník ťukne „Odmítám“ a potvrdí | nabídka odmítnutá, událost `quote.declined` od zákazníka z odkazu |
 * | nabídka přijatá, stažená nebo prošlá | formulář odmítnutí není, starý formulář dá text pro zákazníka |
 * | po odmítnutí otevře odkaz znovu | stránka řekne, že je nabídka odmítnutá, přijetí ani odmítnutí nenabídne |
 * | zrušený odkaz | stránka „odkaz neplatí“ |
 */

// Nabídka z `Quotes::content()` platí do 5. 12. 2026.
beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague')));

/** Odeslaná nabídka u nové zakázky a odkaz pro zákazníka (nebo kontaktní osobu); vrací firmu, nabídku a token. */
function portalDeclineScene(bool $viaContact = false): array
{
    $company = Companies::create('Hájek podlahy');
    $id = Quotes::create($company);
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();
    $job = Quotes::load($company, $id)->job_id;
    $person = Jobs::load($company, $job)->customer_person_id;
    if ($viaContact) {
        $person = People::create($company, 'Petr Výbor', '+420777000222');
        Jobs::run($company, new AddJobContact($job, $person));
    }

    return [$company, $id, app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $person)];
}

/**
 * Pole formuláře kroku `$step` (skrytá i textová), jak je stránka vykreslila; `null`, když ho stránka nemá.
 *
 * @return array<string, string>|null
 */
function portalDeclineForm(string $token, string $step = 'decline'): ?array
{
    $html = new DOMDocument;
    @$html->loadHTML('<?xml encoding="utf-8"?>'.test()->get("/p/{$token}")->assertOk()->content());
    $xpath = new DOMXPath($html);
    $form = $xpath->query("//form[input[@name='step'][@value='{$step}']]")->item(0);
    if ($form === null) {
        return null;
    }
    $fields = [];
    foreach ($xpath->query('.//input | .//textarea', $form) ?: [] as $field) {
        if ($field instanceof DOMElement) {
            $fields[$field->getAttribute('name')] = $field->getAttribute('value');
        }
    }

    return $fields;
}

/** Druh aktéra událostí `quote.declined` nabídky. */
function portalDeclineActors(Company $company, string $id): array
{
    return CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'quote.declined')->where('aggregate_id', $id)->pluck('actor_kind')->all());
}

it('zákazník i kontaktní osoba nabídku po potvrzení odmítnou s důvodem i bez něj a stránka pak řekne, že je odmítnutá', function (bool $viaContact, string $reason, ?string $stored) {
    [$company, $id, $token] = portalDeclineScene($viaContact);
    $form = portalDeclineForm($token) ?? throw new LogicException('Stránka odmítnutí nenabízí.');
    $page = $this->get("/p/{$token}")->assertSeeInOrder([__('portal.quote.decline.open'), __('portal.quote.decline.question'), __('portal.quote.decline.send')]);

    expect(array_keys($form))->toBe(['step', 'subject', 'key', 'reason'])
        ->and($form['subject'])->toBe(Quotes::revision($company, $id)->id)
        ->and($page->content())->toContain('<details>')->toContain('maxlength="'.DeclineQuote::REASON_LIMIT.'"');
    $this->post("/p/{$token}", [...$form, 'reason' => $reason])->assertRedirect("/p/{$token}")->assertStatus(303);
    $quote = Quotes::load($company, $id);

    expect($quote->state)->toBe(Quote::DECLINED)
        ->and($quote->decline_reason)->toBe($stored)
        ->and(portalDeclineActors($company, $id))->toBe([ActorKind::CustomerLink->value])
        ->and(portalDeclineForm($token))->toBeNull()
        ->and(portalDeclineForm($token, 'accept'))->toBeNull()
        ->and(portalDeclineForm($token, 'ask'))->not->toBeNull();
    $this->get("/p/{$token}")->assertSee(__('portal.quote.state.declined'));
})->with([
    'zákazník s důvodem' => [false, '  Je to na nás moc drahé.  ', 'Je to na nás moc drahé.'],
    'kontaktní osoba bez důvodu' => [true, '', null],
    'jen mezery' => [false, '   ', null],
]);

it('dvojí odeslání téhož formuláře odmítne jednou a podruhé přehraje výsledek; přijetí ze staré stránky už neprojde', function () {
    [$company, $id, $token] = portalDeclineScene();
    $accept = portalDeclineForm($token, 'accept') ?? throw new LogicException('Stránka přijetí nenabízí.');
    $form = portalDeclineForm($token) ?? throw new LogicException('Stránka odmítnutí nenabízí.');

    $this->post("/p/{$token}", $form)->assertStatus(303);
    $this->post("/p/{$token}", $form)->assertStatus(303);
    $this->post("/p/{$token}", $accept)->assertStatus(422)->assertSee(__('portal.rejection.quote_not_awaiting_acceptance'));

    expect(portalDeclineActors($company, $id))->toHaveCount(1)
        ->and(Quotes::load($company, $id)->state)->toBe(Quote::DECLINED);
});

it('přijatou, staženou ani prošlou nabídku stránka odmítnout nenabídne a formulář otevřený předtím nic neodmítne', function (Closure $close, string $text) {
    [$company, $id, $token] = portalDeclineScene();
    $form = portalDeclineForm($token) ?? throw new LogicException('Stránka odmítnutí nenabízí.');
    $state = $close($company, $id);

    expect(portalDeclineForm($token))->toBeNull();
    $this->post("/p/{$token}", $form)->assertStatus(422)->assertSee(__($text));

    expect(Quotes::load($company, $id)->state)->toBe($state)
        ->and(portalDeclineActors($company, $id))->toBe([]);
})->with([
    'přijatá' => [function (Company $company, string $id) {
        Quotes::setState($company, $id, Quote::ACCEPTED);

        return Quote::ACCEPTED;
    }, 'portal.rejection.quote_not_awaiting_acceptance'],
    'stažená' => [function (Company $company, string $id) {
        expect(Quotes::run($company, new WithdrawQuote($id, 2))->ok())->toBeTrue();

        return Quote::WITHDRAWN;
    }, 'portal.rejection.quote_withdrawn'],
    'prošlá' => [function () {
        test()->travelTo(CarbonImmutable::parse('2026-12-06 00:01', 'Europe/Prague'));

        return Quote::SENT;
    }, 'portal.rejection.quote_not_awaiting_acceptance'],
]);

it('když mezitím odešla novější verze, odmítnutí ukázané verze se neprovede a zákazník dostane text pro sebe', function () {
    [$company, $id, $token] = portalDeclineScene();
    $form = portalDeclineForm($token) ?? throw new LogicException('Stránka odmítnutí nenabízí.');
    expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Jen obývák')))->ok())->toBeTrue()
        ->and(Quotes::run($company, SendQuote::direct($id, 3))->ok())->toBeTrue();

    $this->post("/p/{$token}", $form)->assertStatus(422)->assertSee(__('portal.rejection.quote_changed'))->assertSee('Jen obývák');

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
});

it('příliš dlouhý nebo nečitelný důvod nic neodmítne, zákazník dostane text pro sebe a čitelný důvod zůstane ve formuláři', function (string $reason, string $text, bool $kept) {
    [$company, $id, $token] = portalDeclineScene();
    $form = portalDeclineForm($token) ?? throw new LogicException('Stránka odmítnutí nenabízí.');

    $page = $this->post("/p/{$token}", [...$form, 'reason' => $reason])->assertStatus(422)->assertSee(__($text));

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT)
        ->and(str_contains($page->content(), '<details open>'))->toBe($kept)
        ->and(str_contains($page->content(), str_repeat('a', 50)))->toBe($kept);
})->with([
    'delší než mez akce' => [str_repeat('a', DeclineQuote::REASON_LIMIT + 1), 'portal.rejection.quote_decline_reason_too_long', true],
    // NUL uprostřed: na konci by ho ořízl `TrimStrings`.
    'se znakem NUL' => [str_repeat('a', 50)."\0b", 'portal.rejection.invalid_reason', false],
]);

it('předmětem odmítnutí je jen odeslaná verze nabídky zakázky odkazu a zrušený odkaz nic neodmítne', function (Closure $post) {
    [$company, $id, $token] = portalDeclineScene();

    $post($company, $id, $token)->assertNotFound()->assertSee('Tento odkaz už neplatí');

    expect(Quotes::load($company, $id)->state)->toBe(Quote::SENT);
})->with([
    'ID nabídky místo verze' => [fn (Company $company, string $id, string $token) => test()->post("/p/{$token}", ['step' => 'decline', 'subject' => $id, 'key' => (string) Str::uuid7()])],
    'rozpracovaný koncept nad odeslanou verzí' => [function (Company $company, string $id, string $token) {
        expect(Quotes::run($company, new EditQuote($id, 2, Quotes::content('Jen obývák')))->ok())->toBeTrue();

        return test()->post("/p/{$token}", ['step' => 'decline', 'subject' => Quotes::revision($company, $id)->id, 'key' => (string) Str::uuid7()]);
    }],
    'zrušený odkaz' => [function (Company $company, string $id, string $token) {
        $form = portalDeclineForm($token) ?? throw new LogicException('Stránka odmítnutí nenabízí.');
        $links = app(PortalLinks::class);
        $links->revoke(Rules::tradesman($company), (string) $links->open($token)?->id);

        return test()->post("/p/{$token}", $form);
    }],
]);

it('odmítnutí se nabídne i bez pravdivé věty o dani, kdy přijetí ne: nic nepotvrzuje', function () {
    $quote = new Quote(['state' => Quote::SENT]);
    $quote->id = (string) Str::uuid7();
    $revision = new QuoteRevision(['currency' => 'CZK', 'totals' => ['payable' => 700000, 'vat' => 0, 'recap' => [['vat_mode' => 'neznamy']], 'lines' => [['total' => 700000]]]]);
    $revision->id = (string) Str::uuid7();
    $shown = PortalQuote::of($quote, $revision, [], LocalDate::fromString('2026-11-20'));
    $html = view('portal.page', ['page' => new PortalPage('Hájek podlahy', 'Podlaha', [], 'Bára', [$shown])])->render();

    expect($shown->acceptKey)->toBeNull()
        ->and($shown->declineKey)->not->toBeNull()->not->toBe($shown->questionKey)
        ->and($html)->toContain('value="decline"')->not->toContain('value="accept"');
});
