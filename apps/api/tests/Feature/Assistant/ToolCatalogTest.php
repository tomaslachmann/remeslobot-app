<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\EnquiryBrief\Customer\UpdateEnquiryBriefTool;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\InitiatesCustomerMessage;
use App\Domain\Assistant\Tools\JobDetails\JobDetailsTool;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\OpenJobs\OpenJobsTool;
use App\Domain\Assistant\Tools\ProposeRoomAssignment\ProposeRoomAssignmentTool;
use App\Domain\Assistant\Tools\QuoteAcceptanceLink\SendQuoteAcceptanceLinkTool;
use App\Domain\Assistant\Tools\RefuseContact\RefuseContactTool;
use App\Domain\Assistant\Tools\RelayBillingDetails\RelayBillingDetailsTool;
use App\Domain\Assistant\Tools\SaveCustomerContact\SaveCustomerContactTool;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Assistant\Tools\TradesmanQuestionTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\MarkedQuestionTool;
use Tests\Support\Assistant\NoteTool;
use Tests\Support\Assistant\StrictCatalogTool;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Risk\ChangePriceList;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\RiskTool;

/*
 * Katalog nástrojů a režimy (#345, návrh §1.3, §1.7, §2.1): jeden
 * nástroj na odpověď v režimech zákazníka, rozpočet strict schémat každého režimu a v režimech
 * zákazníka jen čtení, otázky a úkony vůči zákazníkovi; zápis bez dopadu ven jen
 * `relay_customer_note`, `create_enquiry` (#445), `save_customer_contact` (#804), `save_job_address` (#866)
 * a `propose_room_assignment` (#478).
 */

/**
 * Strop volání nástrojů podle režimu (návrh §1.3); režim, který tu není, je chyba. V produkci je
 * dnes registrovaný `customer`, `tradesman`, `dictation` (bez nástrojů, #268) a `watcher` (kostra,
 * #222): `phone` test ověří, až se jeho režim zaregistruje.
 */
/** Rada k počtu volání (#1189, #1272); strop volání režimy nemají, tah hlídá pojistka kol jádra (#1274). */
const MODE_CALL_ADVICE = ['customer' => 5, 'phone' => 5, 'tradesman' => null, 'dictation' => null, 'watcher' => 6, 'drawer_search' => null];

/** Režimy zákazníka: jeden nástroj na odpověď modelu (návrh §1.3). */
const CUSTOMER_MODES = ['customer', 'phone'];

it('rada a paralelní volání registrovaných režimů: zákazník rada po 5 a jedno na odpověď, Hlídač rada po 6', function () {
    $registry = app(TurnModes::class);
    $modes = array_combine($registry->names(), $registry->all());
    $limits = array_map(fn (TurnMode $mode) => $mode->toolCallAdvice(), $modes);
    $parallel = array_map(fn (TurnMode $mode) => $mode->parallelToolCalls(), array_intersect_key($modes, array_flip(CUSTOMER_MODES)));

    expect($modes)->toHaveKey('customer')
        ->and($limits)->toBe(array_intersect_key(MODE_CALL_ADVICE, $limits))
        ->and(array_diff_key($limits, MODE_CALL_ADVICE))->toBe([])
        ->and(array_filter($parallel))->toBe([]);
});

/**
 * Seznam nástrojů každého režimu (#345, #212); nový nástroj nebo režim se tu připíše vědomě.
 * Nástroj podržení termínu `hold_appointment` (G1, G2, G5), nová poptávka `create_enquiry` (#445), poznámka od zákazníka `relay_customer_note`
 * (G3) a čtecí nástroje subjektu `list_open_jobs`, `get_job_details` (část 4c, zakladatel 4. 11. 2026: „Jen
 * customer a phone“) a `list_free_slots` (#435) jsou v režimech zákazníka. Samostatný `propose_*` v1 nemá
 * (G4): návrh vzniká rozhodnutím brány „navrhni“, explicitní `propose_*` přijdou s doménami
 * (#1160, #48). Dohodu z věty řemeslníka navrhuje `propose_rule` (#261) v režimu řemeslník; s důkazem i Hlídač (#1214). Sloučení dvou záznamů téhož člověka navrhuje `propose_person_merge` (#1113) jen v režimu řemeslník. `reply_customer` (#623) je zatím jen v režimu zákazník: telefon přinese #632;
 * řemeslník píše zákazníkovi jediným nástrojem `write_customer` (#2064; odejde, nebo počká na jeho ano podle dohody) a paměť si zapisuje a zapomíná s ním (`remember`, #872; `forget_memory`, #905); drobnost, které si všimla sama, si zapíše i Hlídač (`remember`, #1221). `skip_customer_reply` (#827) projde jen v navazujícím tahu, stejně jako jiný čas podržení `suggest_other_time` (#1073). Nabídnutý čas na „ano“ zákazníka potvrdí `confirm_offered_time` (#1083), jen v režimu zákazník. Odvolaný podržený termín zákazníka uvolní `withdraw_held_time` (#1210), taky jen v režimu zákazník.
 * Výmaz údajů člověka navrhne kartou s podpisem `propose_person_erasure` (#1568) jen v režimu řemeslník; zákazník o něj žádá přes `ask_tradesman`.
 * Zákaz kontaktu „nepište mi“ zapíše `refuse_contact` (#1038) v režimech zákazníka a telefonu.
 * Fakturační údaje zákazníka dohledá v registru firem `search_business_register` a zápis navrhne `propose_billing_details` (#48), jen v režimu řemeslník.
 * Údaje vlastní firmy navrhne kartou `propose_company_details` (#1474), jen v režimu řemeslník.
 * Bankovní účet firmy navrhne kartou s podpisem `propose_bank_account` a přečte `list_bank_accounts` (#1557), jen v režimu řemeslník.
 * Svá zařízení přečte `list_devices` a jiné zařízení navrhne odhlásit kartou s podpisem `propose_device_sign_out` (#1633), jen v režimu řemeslník.
 * Strop doplatku navrhne změnit kartou s podpisem `propose_overage_cap` (#1637), jen v režimu řemeslník.
 * Přístup nabídne kartou Povolit / Teď ne `offer_access` v rozhovoru i z porady (#1634); vypnutí přístupu na výslovný pokyn provede hned `revoke_access`, jen v režimu řemeslník.
 * Položku ceníku z věty řemeslníka zapíše nepotvrzenou s kartou „Uložit do ceníku?“ `add_price_list_item` (#1481), jen v režimu řemeslník.
 * Cenu potvrzené položky ceníku změní kartou s podpisem `change_price_list_item_price` (#1551) jen při myšlení Hlídače (#1224); řemeslník tentýž příkaz dostane z `edit_price_list_item` (review #2108 S2).
 * Položku ceníku opraví (nepotvrzenou hned, potvrzenou kartou s podpisem, i samotnou cenu) `edit_price_list_item` a vyřadí kartou s podpisem `retire_price_list_item` (#525), jen v režimu řemeslník.
 * Rozhodnutí myslícího tahu `stay_silent` a `revisit_at` (#1092) má jen Hlídač.
 * Zápis poptávky (#1197) má zákazník a telefon `update_enquiry_brief`, řemeslník a Hlídač `update_job_brief` (#715).
 * Porada vyvolá zamyšlení nad člověkem nebo zakázkou nástrojem `wake_subject` (#263), který má jen Hlídač.
 * S řemeslníkem mluví Hlídač otázkou `ask_for_decision` a oznámením `notify_tradesman`, které má jen on (#1157).
 * Zákazníkovi píše Hlídač šablonou z kódu `send_customer_template` (#227), tu má jen on, a vlastním textem po kontrole tvrzení `write_customer` (#1281), ten má i řemeslník (#1997).
 * Úsudek nad „Poslat znovu?“, když zákazník mezitím napsal, `resend_message` a `withdraw_message` (#199) má jen Hlídač.
 * Měsíční balík účetní nabídne řemeslníkovi k poslání jen Hlídač `offer_accountant_pack` (#2442); bez jeho souhlasu se nic neodešle.
 * Řešení srážky dvou zákazníků navrhne řemeslníkovi jen Hlídač `propose_collision_resolution` (#352, D1); bez jeho souhlasu se nic nestane.
 * Svou kartu z myšlení vezme Hlídač zpátky přes `withdraw_own_proposal` (#1171), řemeslník v rozhovoru přes `withdraw_proposal`.
 * Stav zakázky z odpovědi řemeslníka na otázku myšlení změní jen Hlídač `change_job_status_on_answer` (#1914); v rozhovoru `change_job_status`.
 * Čtení šuplíku `search_records`, `list_records` a `get_record` (#843) má řemeslník a Hlídač (zakladatel
 * 9. 11. 2026: „Hlídač čte“), zákazník a telefon nikdy. Hledání z lišty v Šuplíku (`drawer_search`, #896)
 * má jen tahle tři čtení, součet `get_total` (#930) a nástroj na odpověď `answer_search` (#845), který jinde není.
 * Součet `get_total` má i řemeslník v rozhovoru (#923, zakladatel 9. 11. 2026: „I v rozhovoru“), zákazník nikdy.
 * Kalendář dne a týdne `get_day_schedule`, `get_week_schedule` má řemeslník a Hlídač (#1171, kalendář zastupovaného člena).
 * Jiné volné časy místo termínu, který nevyšel, `alternative_slots` má jen Hlídač (#231 část 4).
 * Zápis platby `record_payment` a její storno `reverse_payment` (#52) má jen řemeslník: platby spravuje vlastník, zákazník ani Hlídač ne.
 * Kartu zápisu platby z odpovědi řemeslníka na otázku myšlení navrhne jen Hlídač `record_payment_on_answer` (#1520); zapíše ji až souhlas řemeslníka.
 * Účtenku z fotky `read_receipt` a její upřesnění `clarify_cost` (#504) má jen řemeslník: fotku do rozhovoru posílá on; zrušení a obnovení nákladu `cancel_cost` (#1544) taky.
 * Word, Excel a PDF od zákazníka čte `read_file` (#2284), jen v režimu řemeslník; zákazník k souborům firmy nemá přístup.
 * Dobropis z věty řemeslníka navrhne `propose_credit_note` (#54) jen v režimu řemeslník.
 * Fakturu z věty řemeslníka navrhne kartou `propose_invoice` (#1506) jen v režimu řemeslník; zákazník doklady nezakládá.
 * Koncept nabídky z věty řemeslníka založí a upraví `draft_quote` (#1529) jen v režimu řemeslník; zákazník ani Hlídač ne.
 * Slevu řečenou větou zapíše do nové verze nabídky `discount_quote` (#47) jen v režimu řemeslník; zákazník ani Hlídač ne.
 * Kartu k odeslání nabídky založí `send_quote` (#1531) jen v režimu řemeslník; zákazník ani Hlídač ne.
 * Kartu „Poslat znovu?“ k vystavenému dokladu založí `resend_document` (#1512) jen v režimu řemeslník; zákazník se ptá přes `ask_tradesman`.
 * Nezaplacenou fakturu zákazníkovi připomene šablonou `remind_invoice` (#53) jen v režimu řemeslník; o odeslání, nebo jeho ano rozhoduje dohoda.
 * Export všech dat firmy spustí `export_company_data` a podklady pro účetní připraví `prepare_accountant_pack` (#1624) jen v režimu řemeslník; ven nic nejde.
 * Podklady pošle účetní `send_accountant_pack` (#1626) jen v režimu řemeslník; o kartě, nebo odeslání rozhoduje dohoda.
 * Kartu ke stažení odeslané nabídky založí `withdraw_quote` (#1541) jen v režimu řemeslník; zákazník ani Hlídač ne.
 * Pracovní dobu z věty řemeslníka navrhne `propose_working_hours` (#1644), jen v režimu řemeslník.
 * Místnost člověka, kde řemeslník píše sám, otevře `open_person_room` (#1992) jen v režimu řemeslník; zákazník ani Hlídač ne.
 * Obor a region z věty řemeslníka navrhne `propose_trade_and_region` (#307), jen v režimu řemeslník.
 * Oslovení (tykání, vykání) z věty řemeslníka navrhne `propose_tradesman_address` (#1646), jen v režimu řemeslník.
 * Výchozí místo, odkud řemeslník vyjíždí („vyjíždím z Řevnic“), navrhne `propose_home_base` (#870), jen v režimu řemeslník; zákazník adresu nikdy nevidí.
 * Oslovení v rozhovoru („říkej mi Pepo“) navrhne `propose_tradesman_salutation` (#1651), jen v režimu řemeslník.
 * Tvary jeho jména z věty řemeslníka navrhne `propose_account_name_forms` (#1651), jen v režimu řemeslník.
 * Výchozí dohody oboru při seznámení navrhne kartou `propose_rule_templates` (#305), jen v režimu řemeslník.
 * Na čekající kartu odpoví Bára za řemeslníka podle jeho věty `answer_card` (#1604, #1809), jen v režimu řemeslník.
 * Domluvený termín zákazník zruší `cancel_agreed_time` a přesune `move_agreed_time` (#1605), v režimech zákazníka a telefonu.
 * Termín domluvený mimo aplikaci zapíše z věty řemeslníka `record_agreed_appointment` (#1599), jen v režimu řemeslník.
 * Zakázku z věty řemeslníka založí `create_job` (#1573), jen v režimu řemeslník.
 * Název a adresu zakázky opraví z věty řemeslníka `update_job` (#1575), jen v režimu řemeslník.
 * Kontaktní osobu zakázky přidá z věty řemeslníka `update_job_contact` (#1567), jen v režimu řemeslník; zákazník ji jen předá.
 * Zápisník (seznamy věcí řemeslníka, třeba nákup) zapisuje a odškrtává z věty řemeslníka `notebook` (#299), jen v režimu řemeslník; zákazník ho nemá.
 * Termín z věty řemeslníka nabídne zákazníkovi kartou `offer_appointment` (#1599), jen v režimu řemeslník.
 * Kolik u zakázky zbývá na práci spočítá `job_work_balance` (#1467), jen v režimu řemeslník; finance zakázky zákazník nevidí.
 * Odpověď na dotaz o účtu (minuty, strop doplatku, útrata za model, proč Bára šetří) čte `get_account_overview` (#1631), jen v režimu řemeslník; zákazník o účtu nic neví.
 * Součet, rozdíl a násobek částek spočítá `calculate` (#1890), jen v režimu řemeslník; zákazník nástroj nemá.
 * Počítání s daty `calculate_date` (#1896: den k datu, posun, rozdíl, pracovní dny) mají řemeslník i zákazník; kalendář firmy nečte, tak ho nemá ani Hlídač ani telefon.
 * Termín z věty řemeslníka zruší `cancel_appointment` (#1602) se zprávou kartou a omyl bez zprávy `cancel_mistaken_appointment`; jen v režimu řemeslník.
 * Termín z věty řemeslníka přesune `reschedule_appointment` (#1601) se zprávou kartou, kterou s dohodou o termínech schválí dohoda, a přesun domluvený mimo aplikaci `record_agreed_reschedule` (#1913); jen v režimu řemeslník.
 * Rozpracovaný koncept faktury nebo dobropisu zahodí `discard_draft` (#1514), jen v režimu řemeslník; zákazník doklady nemění.
 * Doklad bez zakázky přiřadí k zakázce téhož zákazníka `assign_document_to_job` (#1882), jen v režimu řemeslník.
 * Člověka nebo kontakt z věty řemeslníka zapíše `record_person` (#1563), jen v režimu řemeslník; zákazník data lidí nemění.
 * Odpověď řemeslníka na otázku „soukromý i zákazník“ zapíše `answer_contact_question` (#1571), jen v režimu řemeslník; zákazník o kontaktech řemeslníka neví.
 * Stav zakázky z věty řemeslníka změní `change_job_status` (#1574), jen v režimu řemeslník; zákazník stav nemění.
 * Předávací protokol z věty řemeslníka připraví a upraví `draft_handover_protocol` (#1578), jen v režimu řemeslník.
 * Dokument (záruční list, smlouva, dopis) z věty řemeslníka napíše a upraví `draft_paper` (#2286), jen v režimu řemeslník; zákazník dokument nezakládá.
 * Ukončení dohody bez náhrady navrhuje `end_rule` (#1616), jen v režimu řemeslník; zákazník operaci nemá.
 * Dvojice jméno a hlas nabídne `offer_assistant_pairs` a zapíše `choose_assistant_pair` (#1649), jen v režimu řemeslník; zákazník nic nevybírá.
 */
const MODE_TOOLS = [
    'tradesman' => [
        'add_price_list_item',
        'answer_card',
        'answer_contact_question',
        'ask_for_decision',
        'assign_document_to_job',
        'calculate',
        'calculate_date',
        'cancel_appointment',
        'cancel_calendar_entry',
        'cancel_cost',
        'cancel_mistaken_appointment',
        'change_job_status',
        'choose_assistant_pair',
        'clarify_cost',
        'close_handoff',
        'create_job',
        'discard_draft',
        'discount_quote',
        'draft_handover_protocol',
        'draft_paper',
        'draft_quote',
        'edit_price_list_item',
        'end_rule',
        'export_company_data',
        'forget_memory',
        'get_account_overview',
        'get_day_schedule',
        'get_free_time',
        'get_month_schedule',
        'get_person_contact',
        'get_record',
        'get_total',
        'get_week_schedule',
        'job_work_balance',
        'list_bank_accounts',
        'list_calendar_entries',
        'list_devices',
        'list_records',
        'list_visits',
        'name_person',
        'notebook',
        'offer_access',
        'offer_appointment',
        'offer_assistant_pairs',
        'open_person_room',
        'prepare_accountant_pack',
        'propose_account_deletion',
        'propose_account_name_forms',
        'propose_bank_account',
        'propose_billing_details',
        'propose_company_details',
        'propose_credit_note',
        'propose_device_sign_out',
        'propose_home_base',
        'propose_invoice',
        'propose_overage_cap',
        'propose_person_erasure',
        'propose_person_merge',
        'propose_rule',
        'propose_rule_templates',
        'propose_template_wording',
        'propose_trade_and_region',
        'propose_tradesman_address',
        'propose_tradesman_salutation',
        'propose_working_hours',
        'read_file',
        'read_price_list',
        'read_receipt',
        'record_absence',
        'record_agreed_appointment',
        'record_agreed_reschedule',
        'record_busy_time',
        'record_cost',
        'record_payment',
        'record_person',
        'remember',
        'remind_invoice',
        'reschedule_appointment',
        'resend_document',
        'retire_price_list_item',
        'reverse_payment',
        'revoke_access',
        'search_business_register',
        'search_records',
        'send_accountant_pack',
        'send_quote',
        'update_job',
        'update_job_brief',
        'update_job_contact',
        'withdraw_proposal',
        'withdraw_quote',
        'write_customer',
    ],
    'customer' => [
        'ask_tradesman',
        'calculate_date',
        'cancel_agreed_time',
        'confirm_offered_time',
        'create_enquiry',
        'get_job_details',
        'hold_appointment',
        'list_documents_without_job',
        'list_free_slots',
        'list_open_jobs',
        'move_agreed_time',
        'propose_room_assignment',
        'refuse_contact',
        'relay_billing_details',
        'relay_customer_note',
        'reply_customer',
        'save_customer_contact',
        'save_job_address',
        'send_quote_acceptance_link',
        'skip_customer_reply',
        'suggest_other_time',
        'update_enquiry_brief',
        'withdraw_held_time',
    ],
    'phone' => [
        'ask_tradesman',
        'cancel_agreed_time',
        'create_enquiry',
        'get_job_details',
        'hold_appointment',
        'list_free_slots',
        'list_open_jobs',
        'move_agreed_time',
        'refuse_contact',
        'relay_customer_note',
        'update_enquiry_brief',
    ],
    'watcher' => [
        'alternative_slots',
        'ask_for_decision',
        'change_job_status_on_answer',
        'change_price_list_item_price',
        'get_day_schedule',
        'get_record',
        'get_week_schedule',
        'list_records',
        'notify_tradesman',
        'offer_access',
        'offer_accountant_pack',
        'propose_collision_resolution',
        'propose_rule',
        'record_payment_on_answer',
        'remember',
        'resend_message',
        'revisit_at',
        'search_records',
        'send_customer_template',
        'stay_silent',
        'update_job_brief',
        'wake_subject',
        'withdraw_message',
        'withdraw_own_proposal',
        'write_customer',
    ],
    'dictation' => [],
    'drawer_search' => [
        'answer_search',
        'get_record',
        'get_total',
        'list_records',
        'search_records',
    ],
];

it('každý režim má připnutý seznam nástrojů', function () {
    $tools = app(TurnTools::class);
    $lists = array_combine(
        array_map(fn (AssistantMode $mode) => $mode->value, AssistantMode::cases()),
        array_map(fn (AssistantMode $mode) => array_map(fn (TurnTool $tool) => $tool->name(), $tools->forMode($mode)), AssistantMode::cases()),
    );

    expect($lists)->toBe(MODE_TOOLS);
});

it('řemeslník má jediný nástroj vlastní zprávy zákazníkovi: write_customer, druhý nástroj zprávy v katalogu není (#2064)', function () {
    $tools = app(TurnTools::class)->forMode(AssistantMode::Tradesman);
    $initiating = array_values(array_map(fn (TurnTool $tool) => $tool->name(), array_filter($tools, fn (TurnTool $tool) => $tool instanceof InitiatesCustomerMessage)));
    $names = array_map(fn (TurnTool $tool) => $tool->name(), $tools);

    expect($initiating)->toBe([WriteCustomerTool::NAME])
        ->and($names)->not->toContain('draft_customer_message')
        ->and(array_filter($tools, fn (TurnTool $tool) => str_contains($tool->definition()->description.$tool->definition()->parametersSchema, 'draft_customer_message')))->toBe([]);
});

it('pozdrav po tichu (#795) má řemeslníkův režim u write_customer: v popisu nástroje i v pokynu režimu', function () {
    $rule = 'Výchozí je začít rovnou věcí. Krátkým pozdravem, třeba „Dobrý den,“, začni jen tehdy, když máš v tomto tahu last_message_age z get_person_contact a ukazuje delší ticho (posuď sama); bez last_message_age začni rovnou věcí.';
    [$tool] = array_values(array_filter(app(TurnTools::class)->forMode(AssistantMode::Tradesman), fn (TurnTool $tool) => $tool->name() === WriteCustomerTool::NAME));

    expect($tool->definition()->description)->toContain($rule)
        ->and((string) file_get_contents(app_path('Domain/Assistant/Modes/Tradesman/instructions.md')))->toContain($rule);
});

it('strict schémata každého režimu se vejdou do rozpočtu jednoho requestu', function (AssistantMode $mode) {
    expect(app(TurnTools::class)->budget($mode)->violations())->toBe([]);
})->with(AssistantMode::cases());

it('katalog, jehož strict schémata se do rozpočtu režimu nevejdou, je chyba registrace', function () {
    $strict = array_map(fn (int $i) => new StrictCatalogTool('strict_'.chr(96 + $i)), range(1, 13));

    expect(fn () => new TurnTools($strict))->toThrow(LogicException::class, 'Nástroje režimu customer se nevejdou do rozpočtu schémat: 13 strict nástrojů, nejvýš 12.');
});

it('režimy zákazníka mají jen čtení, otázky a úkony vůči zákazníkovi; zápis bez dopadu ven jen relay_customer_note, create_enquiry, save_customer_contact, save_job_address, propose_room_assignment, relay_billing_details a send_quote_acceptance_link', function () {
    $tools = app(TurnTools::class);
    $writeInternal = fn (AssistantMode $mode) => array_values(array_map(
        fn (TurnTool $tool) => $tool->name(),
        array_filter($tools->forMode($mode), fn (TurnTool $tool) => ToolClasses::of($tool) === 'write_internal'),
    ));

    // Kritérium #345: allowlist `customer`/`phone` pro `write_internal`: `relay_customer_note` (G3)
    // a nová poptávka `create_enquiry` (#445, zakladatel: „Ano, z každé nové žádosti“); jméno a kontakt z výlohy `save_customer_contact` (#804), místo realizace `save_job_address` (#866) a návrh přiřazení místnosti bez člověka `propose_room_assignment` (#478) a fakturační údaje od zákazníka `relay_billing_details` (#1564) a zpráva řemeslníkovi u odkazu na přijetí nabídky `send_quote_acceptance_link` (#1962) jen v režimu zákazník; zápis poptávky `update_enquiry_brief` (#1197) a zákaz kontaktu `refuse_contact` (#1038) v obou.
    expect(ToolClasses::customerViolations($tools))->toBe([])
        ->and($writeInternal(AssistantMode::Customer))->toBe([
            OpenEnquiryTool::NAME,
            ProposeRoomAssignmentTool::NAME,
            RefuseContactTool::NAME,
            RelayBillingDetailsTool::NAME,
            NoteFromCustomerTool::NAME,
            SaveCustomerContactTool::NAME,
            SaveJobAddressTool::NAME,
            SendQuoteAcceptanceLinkTool::NAME,
            UpdateEnquiryBriefTool::NAME,
        ])
        ->and($writeInternal(AssistantMode::Phone))->toBe([
            OpenEnquiryTool::NAME,
            RefuseContactTool::NAME,
            NoteFromCustomerTool::NAME,
            UpdateEnquiryBriefTool::NAME,
        ]);
});

it('čtecí nástroje subjektu list_open_jobs, get_job_details a list_free_slots mají třídu čtení (část 4c #345, #435)', function () {
    $tools = app(TurnTools::class);

    expect(ToolClasses::of($tools->get(OpenJobsTool::NAME)))->toBe('read')
        ->and(ToolClasses::of($tools->get(JobDetailsTool::NAME)))->toBe('read')
        ->and(ToolClasses::of($tools->get(FreeSlotsTool::NAME)))->toBe('read');
});

it('čtení šuplíku je třída čtení a není v žádném režimu zákazníka (#843)', function (string $tool) {
    $module = app(TurnTools::class)->get($tool);

    expect(ToolClasses::of($module))->toBe('read')
        ->and(array_filter(ToolClasses::CUSTOMER_MODES, fn (AssistantMode $mode) => in_array($mode, $module->modes(), true)))->toBe([]);
})->with(['search_records', 'list_records', 'get_record', 'get_total', 'get_account_overview']);

it('ask_tradesman i ask_for_decision jsou třída otázka řemeslníkovi (návrh §1.4), ne zápis bez dopadu ven', function (string $tool) {
    // Rozhodnutí manažera k #379 S5: otázka není zápis bez dopadu ven; ten je v allowlistu jen `relay_customer_note`, `create_enquiry` (#445), `save_customer_contact` (#804) a `save_job_address` (#866).
    expect(ToolClasses::of(app(TurnTools::class)->get($tool)))->toBe('ask');
})->with([AskTradesmanTool::NAME, AskForDecisionTool::NAME]);

it('notify_tradesman je zápis bez dopadu ven, ne otázka: odpověď nečeká a zákazník ho nemá (#1157, review #1170 L1)', function () {
    $tool = app(TurnTools::class)->get(NotifyTradesmanTool::NAME);

    expect(ToolClasses::of($tool))->toBe('write_internal')
        ->and($tool)->not->toBeInstanceOf(TradesmanQuestionTool::class);
});

it('nástroj se značkou otázky řemeslníkovi má typ rizika RaiseProposal; značka s jiným typem třídu otázky nedá (review #379 L1)', function () {
    $marked = array_filter(app(TurnTools::class)->all(), fn (TurnTool $tool) => $tool instanceof TradesmanQuestionTool);
    $tools = new TurnTools([
        new MarkedQuestionTool('marked_question', RaiseProposal::class),
        new MarkedQuestionTool('marked_commit', CommitToCustomer::class),
        new MarkedQuestionTool('marked_price_list', ChangePriceList::class),
    ]);

    expect($marked)->not->toBe([])
        ->and(array_filter($marked, fn (TurnTool $tool) => $tool->riskType() !== RaiseProposal::class))->toBe([])
        ->and(array_combine($tools->names(), array_map(fn (TurnTool $tool) => ToolClasses::of($tool), $tools->all())))
        ->toEqual(['marked_question' => 'ask', 'marked_commit' => 'outbound', 'marked_price_list' => 'forbidden_for_customer']);
});

it('test allowlistu režimů zákazníka umí selhat: zápis bez dopadu ven a ceník neprojdou, čtení a závazek ano', function () {
    RiskTool::reset();
    $tools = new TurnTools([
        app(NoteTool::class),
        new LookupTool,
        new RiskTool('price_list', ChangePriceList::class),
        new RiskTool('commit', CommitToCustomer::class),
        // Návrh bez značky otázky řemeslníkovi je zápis bez dopadu ven; projde jen z allowlistu (review #379 L3).
        new RiskTool('raise_note', RaiseProposal::class),
        new RiskTool('relay_customer_note', RaiseProposal::class),
    ]);

    expect(ToolClasses::customerViolations($tools))->toEqualCanonicalizing(['write_note' => 'write_internal', 'price_list' => 'forbidden_for_customer', 'raise_note' => 'write_internal'])
        ->and(ToolClasses::of($tools->get('relay_customer_note')))->toBe('write_internal');
});
