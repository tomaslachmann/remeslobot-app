<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentencePreparation;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceTrigger;
use App\Domain\Assistant\Modes\Tradesman\Changes\PrepareChangeSentence;
use App\Domain\Conversation\Conversation;
use App\Domain\Events\EventConsumers;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversation\ChangeSentences;
use Tests\Support\Conversation\RecordingStream;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Věta o změnách se připraví předem (#461): nová věc v rozhovoru požádá z logu událostí o přípravu
 * věty za minutu, aby ji řemeslník při otevření aplikace dostal hned. Zpráva řemeslníka přípravu
 * nespustí. Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->userId = Proposals::tradesman($this->company);
    RecordingStream::install();
    config(['ai.change_sentence.prepare' => true]);
    // Konzumenti začínají od teď: první běh založí kurzory.
    app(EventConsumers::class)->run();
});

it('nová věc požádá o přípravu věty za minutu; zpráva řemeslníka ne', function () {
    Queue::fake();
    Conversations::append(Actor::tradesman($this->company->id, $this->userId), $this->userId, 'text_user', ['text' => 'Co mám zítra?']);
    app(EventConsumers::class)->run();
    Queue::assertNotPushed(PrepareChangeSentence::class);

    Conversations::assistantText($this->company, $this->userId, 'Zítra v 9:00 Nováková.');
    app(EventConsumers::class)->run();

    Queue::assertPushed(PrepareChangeSentence::class, fn (PrepareChangeSentence $job) => [$job->companyId, $job->userId, $job->delay, $job->limit]
        === [$this->company->id, $this->userId, ChangeSentenceTrigger::DELAY, ChangeSentencePreparation::BACKGROUND_LIMIT]);
    Queue::assertPushed(PrepareChangeSentence::class, 1);
});

it('věta připravená po nové věci čeká na řemeslníka, až otevře aplikaci', function () {
    FakeModel::swap([ChangeSentences::reply('Od rána: zítra v 9:00 máš Novákovou.')]);
    Conversations::assistantText($this->company, $this->userId, 'Zítra v 9:00 Nováková.');

    // Synchronní fronta pustí job hned, jako by uplynula minuta.
    app(EventConsumers::class)->run();

    $page = UserContext::run($this->userId, fn () => CompanyContext::run($this->company->id, fn () => app(Conversation::class)->page()));
    expect($page->changeSentence)->toBe('Od rána: zítra v 9:00 máš Novákovou.')
        ->and($page->changes?->things)->toBe(1);
});
