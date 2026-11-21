<?php

use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Quote;
use Carbon\CarbonImmutable;
use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rooms;

/*
 * Šev 1 (#1295, rozhodnutí orchestrátora 21. 11. 2026 „2A“): „nabídnuto“ v Šuplíku podle odeslané nabídky.
 * Zakázka s nabídkou ve stavu `sent` čeká na zákazníka od odeslání poslední verze, i domluvená (vícepráce);
 * zakázka jen s nabídkami mimo `sent` nečeká; zakázka bez nabídky platí podle stavu nabídnuto jako dřív.
 * Věta „Čeká na tebe“ má dál přednost.
 */

beforeEach(function () {
    $this->travelTo('2026-11-09 09:00:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->customer = People::create($this->firm, 'Jana Horáková', '+420777000131');
});

/** Zakázka zákaznice ze scény, případně posunutá do stavu. */
function sentQuoteJob(mixed $test, string $title, ?JobStatus $status = null, ?string $customer = null): string
{
    $job = Jobs::create($test->firm, $customer ?? $test->customer, $title);
    if ($status !== null) {
        expect(Jobs::run($test->firm, new AdvanceJobStatus($job, $status))->ok())->toBeTrue();
    }

    return $job;
}

/** Nabídka zakázky odeslaná teď; vrátí ID nabídky. */
function sentQuote(mixed $test, string $job): string
{
    $id = CompanyActions::run($test->firm, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($test->firm, new SendQuote($id, 1))->ok())->toBeTrue();

    return $id;
}

/** Údaje zakázky z řádku výpisu; detail musí říct totéž. */
function sentQuoteRow(mixed $test, string $job): array
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->company}/drawer/records?kind=jobs")->assertOk();
    $read = $test->withToken($test->token)->getJson("/api/companies/{$test->company}/drawer/records/jobs/{$job}")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/drawer/records');
    $row = collect($list->json('items'))->firstWhere('address', "jobs/{$job}")['job'];
    expect($read->json('sentence'))->toBe($row['sentence'])->and($read->json('quoted_at'))->toBe($row['quoted_at']);

    return $row;
}

it('odeslaná nabídka čeká na zákazníka od odeslání poslední verze, i u domluvené zakázky s víceprací', function () {
    $enquiry = sentQuoteJob($this, 'Podlaha');
    $agreed = sentQuoteJob($this, 'Koupelna', JobStatus::Agreed);
    $first = sentQuote($this, $enquiry);
    sentQuote($this, $agreed);
    $this->travel(2)->hours();
    expect(Quotes::run($this->firm, new EditQuote($first, 2, Quotes::content('Druhá verze')))->ok())->toBeTrue();
    $draft = sentQuoteRow($this, $enquiry);
    expect(Quotes::run($this->firm, new SendQuote($first, 3))->ok())->toBeTrue();

    $resent = sentQuoteRow($this, $enquiry);

    // Rozpracovaná úprava čas nemění, odeslání druhé verze ano.
    expect(CarbonImmutable::parse($draft['quoted_at'])->equalTo(CarbonImmutable::parse('2026-11-09 09:00:00')))->toBeTrue()
        ->and(CarbonImmutable::parse($resent['quoted_at'])->equalTo(CarbonImmutable::parse('2026-11-09 11:00:00')))->toBeTrue()
        ->and($resent['sentence'])->toBe('waiting_on_customer')
        ->and(sentQuoteRow($this, $agreed))->toMatchArray(['sentence' => 'waiting_on_customer', 'muted' => false]);
});

it('zakázka jen s nabídkami mimo sent na zákazníka nečeká, ani ve stavu nabídnuto', function (?string $state) {
    $job = sentQuoteJob($this, 'Terasa', JobStatus::Quoted);
    if ($state === null) {
        CompanyActions::run($this->firm, new CreateQuote($job, Quotes::content()));
    } else {
        CompanyActions::run($this->firm, new RunStatement('update quotes set state = ? where id = ?', [$state, sentQuote($this, $job)]));
    }

    expect(sentQuoteRow($this, $job))->toMatchArray(['sentence' => null, 'quoted_at' => null, 'muted' => false]);
})->with(['jen koncept' => [null], 'schválená' => [Quote::ACCEPTED], 'odmítnutá' => [Quote::DECLINED], 'prošlá' => [Quote::EXPIRED]]);

it('zakázka bez nabídky ve stavu nabídnuto čeká na zákazníka od změny stavu jako dřív', function () {
    $job = sentQuoteJob($this, 'Plot', JobStatus::Quoted);

    $row = sentQuoteRow($this, $job);

    expect($row['sentence'])->toBe('waiting_on_customer')->and($row['quoted_at'])->not->toBeNull()
        ->and(sentQuoteRow($this, sentQuoteJob($this, 'Kuchyň')))->toMatchArray(['sentence' => null, 'quoted_at' => null]);
});

it('když termín čeká na řemeslníka, má věta „Čeká na tebe“ přednost i před odeslanou nabídkou', function () {
    $job = sentQuoteJob($this, 'Schody');
    sentQuote($this, $job);
    $hours = [['08:00', '16:00']];
    CompanyActions::run($this->firm, new SetCalendarSettings([1 => $hours, 2 => $hours, 3 => $hours, 4 => $hours, 5 => $hours], Appointments::SURVEY_MINUTES, null));
    $calendar = new Appointments($this->firm, $this->user->id, $this->customer, $job);
    $calendar->held($calendar->customer(), Appointments::slot('2026-11-12 09:00'));

    expect(sentQuoteRow($this, $job))->toMatchArray(['sentence' => 'waiting_on_you'])
        ->and(sentQuoteRow($this, $job)['quoted_at'])->not->toBeNull();
});

it('uzavřená zakázka s nabídkou, která visí ve stavu sent, nečeká na zákazníka a ztlumená není', function (JobStatus $status, ?CloseReason $reason) {
    $job = sentQuoteJob($this, 'Garáž');
    sentQuote($this, $job);
    expect(Jobs::run($this->firm, new AdvanceJobStatus($job, $status, $reason))->ok())->toBeTrue();
    $this->travel(15)->days();

    expect(sentQuoteRow($this, $job))->toMatchArray(['sentence' => null, 'quoted_at' => null, 'muted' => false]);
})->with(['hotová' => [JobStatus::Completed, null], 'ztracená' => [JobStatus::Lost, CloseReason::Price]]);

it('odeslaná nabídka se ztlumí 14 dní po odeslání; zpráva zákazníka po odeslání i nová verze ztlumení ruší', function () {
    $silent = sentQuoteJob($this, 'Podlaha');
    $answering = People::create($this->firm, 'Petr Svoboda', '+420777000132');
    $answered = sentQuoteJob($this, 'Terasa', null, $answering);
    $resent = sentQuoteJob($this, 'Plot', null, People::create($this->firm, 'Eva Malá', '+420777000133'));
    foreach ([$silent, $answered] as $job) {
        sentQuote($this, $job);
    }
    $quote = sentQuote($this, $resent);
    // Zpráva dostane výslovný čas minutu po odeslání; čas zápisu dávají hodiny databáze, ne cestování v čase.
    $message = Rooms::sms($this->firm, '+420777000132', 'Ještě si to rozmyslím.');
    CompanyActions::run($this->firm, new RunStatement('update room_messages set created_at = ? where id = ?', [CarbonImmutable::now()->addMinute()->toIso8601String(), $message->messageId]));
    $this->travel(13)->days();
    expect(Quotes::run($this->firm, new EditQuote($quote, 2, Quotes::content('Druhá verze')))->ok())->toBeTrue()
        ->and(Quotes::run($this->firm, new SendQuote($quote, 3))->ok())->toBeTrue();
    $thirteen = sentQuoteRow($this, $silent);
    $this->travel(1)->days();

    expect($thirteen)->toMatchArray(['muted' => false])
        ->and(sentQuoteRow($this, $silent))->toMatchArray(['sentence' => 'waiting_on_customer', 'muted' => true])
        ->and(sentQuoteRow($this, $answered))->toMatchArray(['muted' => false])
        ->and(sentQuoteRow($this, $resent))->toMatchArray(['sentence' => 'waiting_on_customer', 'muted' => false]);
});
