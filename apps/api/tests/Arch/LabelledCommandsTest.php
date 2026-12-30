<?php

use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\LabelsKind;
use Tests\TestCase;

/*
 * Paměť o třikrát zahozeném druhu návrhu (#228) vznikne jen u příkazu s českým popisem druhu (`LabelsKind`):
 * identifikátor příkazu řemeslník v Šuplíku vidět nemá. Nový odložený příkaz proto buď popis dostane, nebo se
 * s důvodem zapíše mezi výjimky; bez rozhodnutí test spadne a paměť o něm netiše nechybí.
 */

uses(TestCase::class);

/** Příkazy bez popisu, s důvodem: obsah otázky, ze kterého příkaz vzniká, nebo proč zahozená karta schválení paměť nezakládá. */
const UNLABELLED_COMMANDS = [
    'agree_rule' => 'karta dohody (#261) vzniká z věty řemeslníka v jeho rozhovoru bez zákazníka; zahozená dohoda je jeho rozhodnutí o jedné větě, paměť „Nenavrhovat …“ by mu brala návrhy dalších dohod',
    'cancel_for_tradesman' => 'krok řetězu karty `cancel_appointment` (#1602, zrušení před zprávou) a samotné zrušení u zákazníka, který si zprávy nepřeje (#2064), z věty řemeslníka; řetěz krok s popisem druhu nepřijme (`ChainCommand::SUPPORTED`) a zahozenou kartu nese řetěz',
    'cancel_without_message' => 'karta `cancel_appointment` u zákazníka, kterému Bára sama nepíše (#2064), vzniká z věty řemeslníka o jednom termínu jako `cancel_for_tradesman`; zahozená karta je jeho rozhodnutí o tom termínu, paměť „Nenavrhovat …“ by mu brala další zrušení',
    'chain' => 'řetěz (#352, D7) je jen obal dvou kroků, které řemeslník schvaluje najednou; co karta navrhuje, říkají kroky, ne řetěz, a paměť „Nenavrhovat řetěz“ by nic neříkala',
    'confirm_appointment' => 'vzniká z odpovědi na otázku `RequestContent` (žádost o termín) a z kroku karty `CollisionResolutionContent` (návrh řešení srážky), ne ze schválení',
    'decline_access' => 'vzniká z odpovědi „Teď ne“ na otázku `AccessOfferContent` (nabídka přístupu, #1634), ne ze schválení',
    'decline_appointment' => 'vzniká z odpovědi na otázku `RequestContent` (žádost o termín), ne ze schválení',
    'end_rule' => 'karta ukončení dohody (#1616) vzniká z věty řemeslníka v jeho rozhovoru jako `agree_rule`; zahozená karta je jeho rozhodnutí o jedné dohodě, paměť „Nenavrhovat …“ by mu brala návrhy ukončení dalších dohod',
    'ended_time_message' => 'jen krok řetězu karty `cancel_appointment` (#1602, zpráva po zrušení); řetěz krok s popisem druhu nepřijme (`ChainCommand::SUPPORTED`) a zahozenou kartu nese řetěz',
    'extend_appointment_hold' => 'vzniká z odpovědi „počkat“ na otázku `UnconfirmedContent` (nepotvrzený termín), ne ze schválení',
    'grant_access' => 'vzniká z odpovědi „Povolit“ na otázku `AccessOfferContent` (nabídka přístupu, #1635), ne ze schválení',
    'hold_for_customer' => 'jen krok řetězu karty `offer_appointment` (#1599, podržení před zprávou); řetěz krok s popisem druhu nepřijme (`ChainCommand::SUPPORTED`) a zahozenou kartu nese řetěz',
    'move_appointments' => 'karta přesunů (#1611) vzniká k zápisu nepřítomnosti nebo obsazeného času z věty řemeslníka; zahozená karta je jeho rozhodnutí o těch termínech, paměť „Nenavrhovat …“ by mu brala návrhy u další nepřítomnosti',
    'offered_time_message' => 'jen krok řetězu karty `offer_appointment` (#1599, zpráva po podržení); řetěz krok s popisem druhu nepřijme (`ChainCommand::SUPPORTED`) a zahozenou kartu nese řetěz',
    'place_contact_messages' => 'vzniká z odpovědi na otázku `ContactJobContent` (které zakázky se týká zpráva kontaktní osoby, #137), ne ze schválení',
    'propose_appointment_time' => 'vzniká z odpovědi na otázku `TimeContent` (jiný čas termínu), ne ze schválení',
    'release_appointment' => 'vzniká z odpovědi „uvolnit“ na otázku `UnconfirmedContent` (nepotvrzený termín), ne ze schválení',
    'settle_invoice_reminder' => 'vzniká z odpovědi na otázku na platbu (`HandoffContent` s volbami `PaymentChoices`, #1522), ne ze schválení',
    'release_lost_collision' => 'vzniká z kroku karty `CollisionResolutionContent` (návrh řešení srážky), ne ze schválení',
    'remember_customer_note' => 'vzniká z odpovědi na otázku `CustomerNoteContent` (poznámka od zákazníka), ne ze schválení',
    'resolve_phone_contact' => 'vzniká z odpovědi na otázku `PhoneContactContent` (zpráva z čísla, které je jen v kontaktech, #238), ne ze schválení',
    'send_over_initiated_limit' => 'vzniká z odpovědi na otázku `InitiatedLimitContent` (strop zahajovaných zpráv), ne ze schválení',
    'set_weekend_reminders' => 'vzniká z odpovědi na otázku `WeekendRemindersContent` (připomínky o víkendu), ne ze schválení',
];

test('každý odložený příkaz má český popis druhu, nebo výslovnou výjimku s důvodem', function () {
    $commands = app(DeferredCommands::class)->all();
    $unlabelled = array_values(array_map(fn ($command) => $command->name(), array_filter($commands, fn ($command) => ! $command instanceof LabelsKind)));
    sort($unlabelled);
    $exceptions = array_keys(UNLABELLED_COMMANDS);
    sort($exceptions);

    expect($unlabelled)->toBe($exceptions, 'Příkaz bez `LabelsKind` je buď nový (doplň popis), nebo má zastaralou výjimku.')
        ->and(array_filter(UNLABELLED_COMMANDS, fn (string $reason) => trim($reason) === ''))->toBe([]);
});

test('popis druhu je česká fráze, ne identifikátor ani prázdný text', function () {
    $labels = array_map(fn (LabelsKind $command) => $command->kindLabel(), array_filter(app(DeferredCommands::class)->all(), fn ($command) => $command instanceof LabelsKind));

    expect($labels)->not->toBe([]);
    foreach ($labels as $label) {
        expect(trim($label))->not->toBe('')->and($label)->not->toContain('_');
    }
});
