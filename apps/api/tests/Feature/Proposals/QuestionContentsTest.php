<?php

use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Question\QuestionContents;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Obsah otázky je modul v registru podle diskriminátoru `kind` (review #157): nový obsah
 * = nový modul, druh otázky se nemění. Odpověď a připomenutí (#31) platí pro každý obsah.
 */

beforeEach(fn () => Proposals::registerTestModules());

const HANDOFF_QUESTION = [
    'kind' => 'handoff',
    'reason' => 'tool_limit',
    'after_input_id' => null,
    'last_input_id' => '01a19d9d-c08c-73f4-b6b1-fc00da0f5d69',
    'pending_tools' => [],
    'customer_notified' => false,
];

it('obsah registrovaný jen v testu projde otázkou beze změny druhu, i s vlastními možnostmi', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $question = Proposals::id(Proposals::raise($a, 'question', ['kind' => 'test_yes_no', 'text' => 'Mám to potvrdit?'], $room));
    $user = Proposals::tradesman($a);

    expect(Proposals::answer($a, $user, $question, ['option' => 'možná'])->data['code'])->toBe('invalid_answer')
        ->and(Proposals::answer($a, $user, $question, ['option' => 'ano'])->ok())->toBeTrue()
        ->and(Proposals::load($a, $question)->answer)->toBe(['option' => 'ano'])
        ->and(app(QuestionContents::class)->find('test_yes_no'))->not->toBeNull();
});

it('předání je otázka: řemeslník odpoví vlastními slovy, možnost nemá, bez odpovědi se jednou připomene (#31)', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a);
    $handoff = Proposals::id(Proposals::raise($a, 'question', HANDOFF_QUESTION, $room));
    $user = Proposals::tradesman($a);

    expect(Proposals::load($a, $handoff)->follow_up)->toBe('remind_once')
        ->and(Proposals::answer($a, $user, $handoff, ['option' => 'zítra'])->data['code'])->toBe('invalid_answer')
        ->and(Proposals::answer($a, $user, $handoff, ['text' => 'Zavolám mu sám.'])->ok())->toBeTrue()
        ->and(Proposals::load($a, $handoff)->status)->toBe(ProposalStatus::Answered);
});
