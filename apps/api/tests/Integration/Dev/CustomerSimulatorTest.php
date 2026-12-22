<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\InboundQuarantine\ScreenInboundMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\UndoWindow;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\DatabaseClock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Contacts\ManualPrivateMarks;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Simulátor zákazníka (#545) přes šev příkazů: `dev:customer-message` předá zprávu do Inboxu jako
 * skutečný kanál s falešným poskytovatelem, Bára (fake model) na ni spustí tah a
 * `dev:customer-messages` ukáže odpověď tak, jak ji zapsala odchozí fronta. Konzumenti vidí jen
 * commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Podlahy Novák');
    app()->instance('env', 'local');
    // Konzumenti začínají od teď: první běh založí kurzory.
    app(EventConsumers::class)->run();
});

/**
 * Zpráva zákazníka z příkazu; vrátí kód a výstup. `Artisan::output()` výstup vyprázdní, čte se jednou.
 *
 * @return array{int, string}
 */
function simulate(Company $company, string $from, string $channel = 'sms', string $text = 'Dobrý den, kape mi baterie.'): array
{
    $code = Artisan::call('dev:customer-message', ['text' => $text, '--company' => $company->id, '--from' => $from, '--channel' => $channel]);

    return [$code, Artisan::output()];
}

/** @param array<string, mixed> $options */
function outboundFeed(Company $company, array $options = []): string
{
    $code = Artisan::call('dev:customer-messages', ['--company' => $company->id, ...$options]);
    $output = Artisan::output();
    expect($code)->toBe(0, $output);

    return $output;
}

/**
 * Příchozí zprávy firmy od nejstarší.
 *
 * @return list<RoomMessage>
 */
function simulatedInbound(Company $company): array
{
    return CompanyContext::run($company->id, fn () => array_values(RoomMessage::query()
        ->where('direction', MessageDirection::Inbound)->orderBy('created_at')->orderBy('id')->get()->all()));
}

/** Tahy, které příchozí zprávy spustily (konzument logu poslal job), proběhnou jako ve workeru. */
function runTriggeredTurns(): void
{
    runQueuedQuarantine();
    Queue::pushed(RunAssistantTurn::class)->each(fn (RunAssistantTurn $job) => app()->call([$job, 'handle']));
}

/** Jako worker: zpráva kanálu s karanténou dostane job karantény a tah až po něm (#1758). */
function runQueuedQuarantine(): void
{
    app(EventConsumers::class)->run();
    Queue::pushed(ScreenInboundMessage::class)->each(fn (ScreenInboundMessage $job) => app()->call([$job, 'handle']));
    app(EventConsumers::class)->run();
}

/**
 * Řádky tabulek, do kterých by příkaz zapsal (vlastník vidí všechny firmy).
 *
 * @return array<string, int>
 */
function simulatorWrites(): array
{
    $tables = ['room_messages', 'rooms', 'persons', 'person_identifiers', 'action_invocations', 'domain_events'];

    return array_combine($tables, array_map(fn (string $table) => DB::connection(Connections::OWNER)->table($table)->count(), $tables));
}

it('zpráva z příkazu je v místnosti nového člověka se správným kanálem a Bára na ni spustí tah', function () {
    Queue::fake();
    FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    $people = People::count($this->company);

    [$code, $output] = simulate($this->company, '+420 731 000 222');
    expect($code)->toBe(0, $output);

    [$message] = simulatedInbound($this->company);
    $identifier = CompanyContext::run($this->company->id, fn () => PersonIdentifier::query()->where('person_id', $message->author_person_id)->sole());
    expect($message)->channel->toBe('sms')->provider->toBe('dev')->body->toBe('Dobrý den, kape mi baterie.')
        ->and(People::count($this->company))->toBe($people + 1)
        ->and(Rooms::room($this->company, $message->room_id)->person_id)->toBe($message->author_person_id)
        ->and([$identifier->type, $identifier->value_normalized])->toBe(['phone', '+420731000222'])
        ->and($output)->toContain("je v místnosti {$message->room_id}");

    runQueuedQuarantine();
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->companyId, $job->subjectId, $job->mode]
        === [$this->company->id, $message->room_id, AssistantMode::Customer]);
    runTriggeredTurns();

    $outgoing = Outbound::outgoing($this->company, $message->room_id);
    expect($outgoing)->toHaveCount(1)
        ->and($outgoing[0])->channel->toBe('sms')->template->toBe(HandoffTemplate::NAME)->reply_to_id->toBe($message->id);
});

it('odesílatele normalizuje stejně jako skutečný kanál: číslo jinak zapsané patří známému člověku', function () {
    $jana = People::create($this->company, 'Jana Nováková', '+420731000111');

    simulate($this->company, '+420 731 000 111');
    simulate($this->company, 'Jana.Novakova@Example.cz', 'email', 'Posílám fotky.');

    [$sms, $email] = simulatedInbound($this->company);
    $emailIdentifier = CompanyContext::run($this->company->id, fn () => PersonIdentifier::query()->where('person_id', $email->author_person_id)->sole());
    expect($sms->author_person_id)->toBe($jana)
        ->and($email)->channel->toBe('email')->author_person_id->not->toBe($jana)
        ->and([$emailIdentifier->type, $emailIdentifier->value_normalized])->toBe(['email', 'jana.novakova@example.cz']);
});

it('výloha založí pro každou simulovanou relaci člověka bez identifikátoru', function () {
    simulate($this->company, '+420731000333', 'storefront', 'Dobrý den.');
    simulate($this->company, '+420731000333', 'storefront', 'Ještě jedna věc.');
    simulate($this->company, '+420731000444', 'storefront', 'Jiný prohlížeč.');

    [$first, $second, $other] = simulatedInbound($this->company);
    expect([$first->channel, $second->channel, $other->channel])->toBe(['storefront', 'storefront', 'storefront'])
        ->and($second->room_id)->toBe($first->room_id)
        ->and($other->room_id)->not->toBe($first->room_id)
        ->and($first->author_person_id)->not->toBeNull()
        ->and($second->author_person_id)->toBe($first->author_person_id)
        ->and($other->author_person_id)->not->toBeNull()->not->toBe($first->author_person_id)
        ->and(Rooms::room($this->company, $first->room_id)->person_id)->toBe($first->author_person_id)
        ->and(CompanyActions::count($this->company, 'person_identifiers'))->toBe(0);
});

it('kanál, na který Bára psaně neodpoví, simulátor odmítne a nic se nezapíše', function (string $channel) {
    $before = simulatorWrites();

    [$code, $output] = simulate($this->company, '+420731000222', $channel);
    expect([$code, trim($output)])->toBe([1, '--channel musí být storefront, sms, email.'])
        ->and(simulatorWrites())->toBe($before);
})->with(['phone', 'share', 'fax']);

it('neplatný odesílatel SMS má jako u webhooku každou zprávu v místnosti bez člověka zvlášť', function () {
    simulate($this->company, 'abc');
    simulate($this->company, 'abc');

    [$first, $second] = simulatedInbound($this->company);
    expect([$first->author_person_id, $second->author_person_id])->toBe([null, null])
        ->and($second->room_id)->not->toBe($first->room_id);
});

it('--follow ukáže odpověď Báry včetně původu a pak každou změnu jejího stavu jednou', function () {
    Queue::fake();
    FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    simulate($this->company, '+420731000222');
    [$input] = simulatedInbound($this->company);
    Sleep::fake(syncWithCarbon: true);
    // Za běhu sledování: v první pauze doběhne tah, ve druhé po okně na vrácení odpověď odešle dispečer.
    $sleeps = 0;
    Sleep::whenFakingSleep(function () use (&$sleeps, $input) {
        if ($sleeps === 0) {
            runTriggeredTurns();
        }
        if ($sleeps === 1) {
            $this->travel(UndoWindow::SECONDS + 1)->seconds();
            // Dispečer čte zralost z hodin databáze (#756 A5).
            DatabaseClock::freeze(now());
            app(Dispatcher::class)->dispatchQueued($this->company->id, Outbound::outgoing($this->company, $input->room_id)[0]->id);
        }
        $sleeps++;
    });

    try {
        $output = outboundFeed($this->company, ['--follow' => true, '--seconds' => 3]);
    } finally {
        // Zastavené hodiny databáze platí na celé sezení spojení (#756 A5).
        Outbound::resetClock();
    }

    [$reply] = Outbound::outgoing($this->company, $input->room_id);
    expect($reply->status)->toBe(OutboundStatus::Sent)
        ->and(substr_count($output, 'sms → bez jména <+420 731 000 222>  [queued · handoff · šablona handoff]'))->toBe(1)
        ->and(substr_count($output, 'sms → bez jména <+420 731 000 222>  [sent · handoff · šablona handoff]'))->toBe(1)
        ->and(strpos($output, '[queued'))->toBeLessThan(strpos($output, '[sent'))
        ->and($output)->toContain(str_replace("\n", "\n    ", $reply->body))
        ->and(Outbound::sms())->toHaveCount(1);
});

it('vypíše šablonu i schválenou odpověď reply_customer s kontaktem kanálu odeslání a nic neodešle', function () {
    // Člověk s telefonem i e-mailem: u SMS se ukáže jen číslo.
    People::run($this->company, new CreatePerson('Jan Novák', roles: [PersonRole::Customer], identifiers: [
        ['type' => 'phone', 'value' => '+420731000111'], ['type' => 'email', 'value' => 'jan@example.cz'],
    ]));
    $sms = Rooms::sms($this->company, '+420731000111');
    $customer = ['room' => (string) $sms->roomId, 'input' => (string) $sms->messageId];
    Outbound::queued($this->company, Outbound::send($this->company, $customer['room'], new HandoffTemplate, InitiatedBy::Handoff, $customer['input']));
    $proposal = Proposals::approval($this->company, $customer['room'], ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'Přijdu ve čtvrtek v 9. <info>zelená</info>'], 'reply_to_input_id' => $customer['input'],
    ]]);
    $reply = new ApprovedReply($proposal, ['text' => 'Přijdu ve čtvrtek v 9. <info>zelená</info>'], Proposals::tradesman($this->company));
    Outbound::queued($this->company, Outbound::send($this->company, $customer['room'], $reply, InitiatedBy::Reply, $customer['input']));

    $output = outboundFeed($this->company);

    expect($output)->toContain('sms → Jan Novák <+420 731 000 111>  [queued · handoff · šablona handoff]')
        ->and($output)->toContain("sms → Jan Novák <+420 731 000 111>  [queued · reply · reply_customer z návrhu {$proposal}]\n    Přijdu ve čtvrtek v 9. <info>zelená</info>")
        ->and($output)->not->toContain('jan@example.cz')
        ->and(strpos($output, 'šablona handoff'))->toBeLessThan(strpos($output, 'reply_customer'))
        ->and(Outbound::sms())->toBe([]);
});

it('ukáže jen zprávy firmy z --company', function () {
    $other = Companies::create('Instalace Dvořák');
    $customer = Outbound::customer($other, 'sms', '+420731000555');
    Outbound::queued($other, Outbound::send($other, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));

    expect(outboundFeed($this->company))->toContain('Zatím žádná odchozí zpráva.')->not->toContain('+420 731 000 555')
        ->and(outboundFeed($other))->toContain('+420 731 000 555');
});

it('neexistující firma skončí srozumitelnou chybou bez zápisu', function (string $command, string $company) {
    $before = simulatorWrites();
    $arguments = $command === 'dev:customer-message' ? ['text' => 'Ahoj', '--from' => '+420731000222'] : ['--follow' => true, '--seconds' => 1];

    expect(Artisan::call($command, ['--company' => $company, ...$arguments]))->toBe(1)
        ->and(Artisan::output())->toContain("Firma {$company} neexistuje.")
        ->and(simulatorWrites())->toBe($before);
})->with(['dev:customer-message', 'dev:customer-messages'])->with([(string) Str::uuid7(), 'podlahy-novak']);

it('mimo místní vývoj s falešnými SMS a e-mailem oba příkazy odmítnou běžet a nic nezapíšou', function (string $command, string $scenario) {
    $before = simulatorWrites();
    match ($scenario) {
        'environment' => app()->instance('env', 'production'),
        'sms' => Config::set('sms.driver', 'real'),
        'email' => Config::set('email.driver', 'ses'),
    };
    $arguments = $command === 'dev:customer-message' ? ['text' => 'Ahoj', '--from' => '+420731000222'] : ['--follow' => true, '--seconds' => 1];

    expect(Artisan::call($command, ['--company' => $this->company->id, ...$arguments]))->toBe(1)
        ->and(trim(Artisan::output()))->toBe("{$command} je dostupné jen v APP_ENV=local se SMS_DRIVER=fake a EMAIL_DRIVER=fake.")
        ->and(simulatorWrites())->toBe($before);
})->with(['dev:customer-message', 'dev:customer-messages'])->with(['environment', 'sms', 'email']);

it('neplatné --limit a --seconds odmítne chybou', function (string $option, string $value) {
    expect(Artisan::call('dev:customer-messages', ['--company' => $this->company->id, '--follow' => true, $option => $value]))->toBe(1)
        ->and(trim(Artisan::output()))->toBe("{$option} musí být celé kladné číslo.");
})->with([['--limit', 'abc'], ['--limit', '0'], ['--seconds', 'abc'], ['--seconds', '0'], ['--seconds', '-5']]);

it('zprávu z čísla, které má vlastník jen v kontaktech telefonu, vyřadí stejně jako skutečná SMS', function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    $owner = Companies::user();
    Companies::addMember($this->company, $owner);
    ManualPrivateMarks::inContacts($this->company->id, $owner->id, '+420731000222');

    [$code, $output] = simulate($this->company, '+420 731 000 222');

    expect($code)->toBe(1)
        ->and($output)->toContain('private_contact')
        ->and(simulatedInbound($this->company))->toBe([]);
});
