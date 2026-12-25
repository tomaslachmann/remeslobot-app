<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Context\ContextAnnotations;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchThread;
use App\Domain\Documents\Actions\RecordManualPayment;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\DrawerTotals;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;

/*
 * Částky ve vláknu hledání (#1718, zakladatel 1. 12. 2026: částku smí Bára říct jen z výsledku nástroje v tomto tahu, #1717):
 * dřívější odpověď, která nesla součet, jde do `history` bez věty (uložená je jen hotová věta s dosazenou částkou) a s údajem
 * `earlier_answer_had_amount`; částku si Bára přečte znovu. Odpověď bez peněz se přehrává větou.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | první hledání sečetlo (`get_total`), druhé „a kolik z toho letos?“ | v promptu není dosazená částka, jen údaj, že odpověď částku měla |
 * | první hledání bez `get_total`, ale se záznamem druhu s mírou pod větou | totéž: jen otázka a údaj, že odpověď částku měla |
 * | první hledání s platbou pod větou (druh nese peníze, i když se nesčítá; #850) | totéž |
 * | první hledání bez peněz | druhé dostane větu odpovědi |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

it('odpověď se součtem jde do historie bez věty a bez částky: druhé hledání ji nemá odkud zopakovat', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    TimeTravel::to($this, '2026-11-09 10:00');
    DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $person = DrawerTotals::personId($scene, 'Adam Novák');
    $total = DrawerTotals::owedId($scene);
    DrawerTotals::known('součet a člověk z přípravy testu: test hlídá jen historii druhého hledání', $total, $person);
    FakeModel::swap([DrawerTotals::answer('Dluží ti {total:1}.', ["summed/{$person}"], [$total]), ReplyTurns::checkPasses()]);
    DrawerSearches::runTurn($scene);

    TimeTravel::to($this, '2026-11-09 10:05');
    DrawerSearches::ask($scene, 'A kolik z toho letos?');
    $second = FakeModel::swap([DrawerTotals::answer('Podívám se znovu.'), ReplyTurns::checkPasses()]);
    DrawerSearches::runTurn($scene);

    $system = $second->prompts()[0]->system;
    expect($system)->toContain('Kolik mi lidi dluží?')->toContain('"earlier_answer_had_amount": true')
        ->and($system)->not->toContain('23 600')->not->toContain('Dluží ti')->not->toContain('"earlier_answer"');
});

it('odpověď bez peněz se přehrává větou jako dřívější odpověď', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    TimeTravel::to($this, '2026-11-09 10:00');
    DrawerSearches::ask($scene, 'Kdo je Adam?');
    $first = FakeModel::swap([Reply::withText('Adam je zákazník.')]);
    DrawerSearches::runTurn($scene);

    TimeTravel::to($this, '2026-11-09 10:05');
    DrawerSearches::ask($scene, 'A Bedřich?');
    $second = FakeModel::swap([DrawerTotals::answer('Bedřich je taky zákazník.'), ReplyTurns::checkPasses()]);
    DrawerSearches::runTurn($scene);

    expect(ContextAnnotations::from($first->prompts()[0])?->subjectParts)->toBe([])
        ->and(ContextAnnotations::from($second->prompts()[0])?->subjectParts)->toBe([DrawerSearchThread::KEY])
        ->and($second->prompts()[0]->system)->toContain('"earlier_answer": "Adam je zákazník."')->not->toContain('had_amount');
});

it('odpověď se záznamem druhu s mírou pod větou, i bez get_total, jde do historie bez věty', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    TimeTravel::to($this, '2026-11-09 10:00');
    DrawerSearches::ask($scene, 'Kdo mi dluží?');
    $person = DrawerTotals::personId($scene, 'Adam Novák');
    DrawerTotals::known('člověk z přípravy testu: test hlídá jen historii druhého hledání', $person);
    FakeModel::swap([DrawerTotals::answer('Dluží ti Adam Novák, částku ti říkám jen z nástroje.', ["summed/{$person}"]), ReplyTurns::checkPasses()]);
    DrawerSearches::runTurn($scene);

    TimeTravel::to($this, '2026-11-09 10:05');
    DrawerSearches::ask($scene, 'A kolik to je?');
    $second = FakeModel::swap([DrawerTotals::answer('Podívám se znovu.'), ReplyTurns::checkPasses()]);
    DrawerSearches::runTurn($scene);

    $system = $second->prompts()[0]->system;
    expect($system)->toContain('Kdo mi dluží?')->toContain('"earlier_answer_had_amount": true')
        ->and($system)->not->toContain('Dluží ti Adam')->not->toContain('"earlier_answer"');
});

it('odpověď s platbou pod větou jde do historie bez věty: platba nese peníze, i když se nesčítá (#850, review #2092 L6)', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $invoice = DocumentDrafts::create($scene->company, job: DocumentDrafts::job($scene->company));
    expect(CompanyActions::run($scene->company, new IssueDocumentContent($invoice, lumpSum: 237500))->ok())->toBeTrue();
    $paid = CompanyActions::run($scene->company, new RecordManualPayment($invoice, 100000), actor: Actor::tradesman($scene->company->id, $scene->workerId));
    expect($paid->ok())->toBeTrue((string) $paid->reason);
    $payment = (string) $paid->data['payment_id'];
    TimeTravel::to($this, '2026-11-09 10:00');
    DrawerSearches::ask($scene, 'Kdo mi zaplatil?');
    DrawerTotals::known('platba z přípravy testu: test hlídá jen historii druhého hledání', $payment);
    FakeModel::swap([DrawerTotals::answer('Zaplatil ti Jan Novák, částku ti říkám jen z nástroje.', ["payments/{$payment}"]), ReplyTurns::checkPasses()]);
    DrawerSearches::runTurn($scene);

    TimeTravel::to($this, '2026-11-09 10:05');
    DrawerSearches::ask($scene, 'A kolik to bylo?');
    $second = FakeModel::swap([DrawerTotals::answer('Podívám se znovu.'), ReplyTurns::checkPasses()]);
    DrawerSearches::runTurn($scene);

    $system = $second->prompts()[0]->system;
    expect($system)->toContain('Kdo mi zaplatil?')->toContain('"earlier_answer_had_amount": true')
        ->and($system)->not->toContain('Zaplatil ti')->not->toContain('"earlier_answer"');
});
