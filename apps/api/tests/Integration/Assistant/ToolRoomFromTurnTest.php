<?php

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Nástroje v1 berou místnost z tahu (`subjectId`), žádný argument modelu ji neurčuje (review #440,
 * kolo 2, S3; dřív úkol pro #345 ve `VerdictCeiling::scopeRefusal()`). Rozsah stropu podle zákazníka
 * dvě místnosti bez člověka nerozliší, proto model nesmí mít jak jinou místnost pojmenovat:
 * argumenty nástrojů jsou připnuté, kód nástrojů z argumentů čte jen je a argumenty navíc
 * (místnost, zpráva, subjekt, zákazník) zákazníka nástroje nezmění.
 */

uses(CleanDatabase::class);

/**
 * Argumenty každého nástroje v1 (cesty vlastností schématu); nový nástroj nebo argument se tu
 * připíše vědomě. Žádný neurčuje místnost, zprávu, subjekt ani zákazníka; `job_id` určuje zakázku,
 * jejíhož zákazníka brána porovná se zákazníkem místnosti tahu (`TurnTool::person()`).
 */
const TOOL_ARGUMENTS = [
    // Jen režim řemeslníka (#1481): položka ceníku firmy tahu, žádný člověk, místnost ani zákazník; karta jde do rozhovoru tahu.
    'add_price_list_item' => ['name', 'unit', 'unit_price', 'vat_code'],
    // Jen Hlídač (#231 část 4): termín je ID agregátu (nebo adresa `appointments/uuid`) ve složce subjektu tahu, žádné ID místnosti.
    'alternative_slots' => ['appointment'],
    // Jen režim řemeslníka (#1604, #1809): kartu ověří kód ve firmě tahu a podle viditelnosti pro řemeslníka; místnost ani zákazníka neurčuje.
    'answer_card' => ['answer', 'proposal_id', 'said'],
    // Jen režim řemeslníka (#1571): člověka (`person_id`) čte kód ve firmě tahu a otázku jen u vlastníka rozhovoru; místnost ani zákazníka neurčuje.
    'answer_contact_question' => ['person_id', 'use_for_work'],
    // Jen režim hledání v šuplíku (#845): adresy v `refs` čte registr ve firmě tahu za toho, kdo se ptá.
    // Zákazníka ani místnost neurčují (`TurnTool::person()` vrací `null`).
    'answer_search' => ['refs', 'text', 'totals'],
    'ask_for_decision' => ['options', 'proposal_ids', 'question', 'topic_kind'],
    // Nabídku z `quote_id` (#1819) ověří kód proti zákazníkovi místnosti tahu, cizí se bere jako neřečená.
    'ask_tradesman' => ['options', 'question', 'quote_id', 'replaces', 'requested_discount_amount', 'requested_discount_bp', 'topic_kind', 'waiting_for'],
    // Jen režim řemeslníka (#1882): zákazníka dává zakázka z `job_id` ověřená ve firmě tahu, doklad vybere kód z jejích kandidátů.
    'assign_document_to_job' => ['document_number', 'job_id'],
    // Kalkulačka (#1890): jen režim řemeslníka, čisté počítání z částek, žádný zákazník ani místnost.
    'calculate' => ['amounts', 'operation', 'quantity'],
    // Řemeslník i zákazník (#1896): čisté počítání s daty v pásmu firmy, žádný zákazník ani místnost.
    'calculate_date' => ['count', 'date', 'operation', 'to', 'unit'],
    // Zákazníka a místnost dává tah; začátek jen vybere domluvený termín zákazníka místnosti, `job_id` jeho zakázku (#1605).
    'cancel_agreed_time' => ['job_id', 'starts_at'],
    // Jen režim řemeslníka (#1602): termín ověří kód ve firmě tahu, zákazníka i místnost karty určí termín, ne model.
    'cancel_appointment' => ['appointment_id', 'said', 'text'],
    'cancel_calendar_entry' => ['entry_id'],
    // Jen režim řemeslníka (#1544): náklad ověří kód ve firmě tahu (RLS), místnost ani zákazníka neurčuje.
    'cancel_cost' => ['cost_id', 'restore'],
    // Jen režim řemeslníka (#1602): omyl bez zprávy; termín ověří kód ve firmě tahu, místnost ani zákazníka neurčuje model.
    'cancel_mistaken_appointment' => ['appointment_id', 'said'],
    // Jako `cancel_agreed_time` (#1605); `parts` je nový čas z kalendáře, místnost ani zákazníka neurčuje.
    'change_appointment_time' => ['job_id', 'parts', 'parts.ends_at', 'parts.starts_at', 'starts_at'],
    // Jen režim řemeslníka (#1574): zakázku z `job_id` ověří kód ve firmě tahu (RLS) a zákazník je zákazník zakázky; místnost neurčuje.
    'change_job_status' => ['close_reason', 'job_id', 'note', 'status'],
    // Jen Hlídač (#1914): zakázku z `job_id` ověří kód ve firmě tahu a zákazník je zákazník zakázky; kartu z `card_id` ověří režim; místnost neurčuje.
    'change_job_status_on_answer' => ['card_id', 'close_reason', 'job_id', 'note', 'status'],
    // Jen režim řemeslníka (#1551): položka ceníku firmy tahu, žádný člověk, místnost ani zákazník; karta jde do rozhovoru tahu.
    'change_price_list_item_price' => ['price_list_item_id', 'unit_price'],
    // Dvojice jméno a hlas (#1649): klíč z pevného výčtu; firmu bere akce z kontextu, ne z argumentu.
    'choose_assistant_pair' => ['pair'],
    // Jen režim řemeslníka (#504): náklad a zakázku ověří kód ve firmě tahu (RLS), místnost ani zákazníka neurčují.
    'clarify_cost' => ['billing', 'cost_id', 'currency', 'description', 'job_id', 'no_receipt', 'overhead', 'purchased_on', 'supplier', 'total'],
    // Jen režim řemeslníka (#616): na kterou věc odpovídá, určuje řemeslník svými slovy (`said`); nástroj
    // zavře jen to, co čeká na něj, a zákazníkovi nic neposílá.
    'close_handoff' => ['proposal_id', 'said', 'tell_customer'],
    // Zákazníka a místnost dává tah; začátek jen vybere nabídnutý čas zákazníka místnosti (#1083).
    'confirm_offered_time' => ['starts_at'],
    'create_appointment' => ['job_id', 'kind', 'parts', 'parts.ends_at', 'parts.starts_at', 'title'],
    // Zákazník poptávky je zákazník místnosti tahu (#445); model dává jen název práce a jestli jde o jinou práci (#1188).
    'create_enquiry' => ['separate_job', 'title'],
    // Jen režim řemeslníka (#1573): člověka (`person_id`) čte `PersonTargets::byId` ve firmě tahu a je zákazníkem nové
    // zakázky; mimo režim řemeslníka zákazníka neurčuje (`person()` vrací `null`), místnost nikdy, zbytek jsou údaje zakázky.
    'create_job' => ['about', 'address', 'open', 'person_id', 'separate_job', 'side', 'status', 'title'],
    // Jen režim řemeslníka (#1514): koncept ověří kód ve firmě tahu (RLS), zakázka ani zákazník jen zúží, které koncepty se nabídnou; místnost neurčují.
    'discard_draft' => ['document_id', 'job_id', 'name', 'person_id'],
    // Jen režim řemeslníka (#47): nabídku z `quote_id` ověří kód ve firmě tahu (RLS) a osoba je zákazník její zakázky; místnost neurčuje.
    'discount_quote' => ['amount_vat', 'discount_amount', 'discount_percent', 'from', 'line_key', 'quote_id', 'remove', 'said'],
    // Jen režim řemeslníka (#1578): zakázku z `job_id` ověří kód ve firmě tahu; osoba je její zákazník, místnost žádná, nic neodchází.
    'draft_handover_protocol' => ['job_id', 'photo_file_ids', 'reservations', 'work'],
    // Jen režim řemeslníka (#2286): dokument z `paper_id` a zakázku z `job_id` ověří kód ve firmě tahu, bez nich člověka
    // (`name`, `person_id`) určí jistě jako `draft_quote`; osoba je zákazník dokumentu nebo zakázky, místnost žádná, nic neodchází.
    'draft_paper' => ['blocks', 'blocks.id', 'blocks.slots', 'blocks.type', 'format', 'job_id', 'name', 'paper_id', 'person_id', 'signers', 'title'],
    // Jen režim řemeslníka (#1529): nabídku z `quote_id` a zakázku z `job_id` ověří kód ve firmě tahu, bez nich zákazníka
    // (`name`, `person_id`) určí jistě jako `propose_invoice`; osoba je zákazník zakázky, místnost žádná, nic neodchází.
    'draft_quote' => ['job_id', 'lines', 'lines.line_key', 'lines.name', 'lines.price_list_item_id', 'lines.quantity', 'lines.unit', 'lines.unit_price', 'lines.vat_code', 'name', 'person_id', 'quote_id', 'valid_days'],
    // Jen režim řemeslníka (#525): položka ceníku firmy tahu, žádný člověk, místnost ani zákazník; karta jde do rozhovoru tahu.
    // Základ cen (#526) je údaj firmy tahu, ne člověka.
    'edit_price_list_item' => ['name', 'price_basis', 'price_list_item_id', 'unit', 'unit_price', 'vat_code'],
    // Jen režim řemeslníka (#1616): ID platné dohody firmy tahu (RLS); místnost ani zákazníka neurčuje, karta jde do rozhovoru tahu.
    'end_rule' => ['rule_version_id'],
    // Jen režim řemeslníka (#1624): všechna data firmy tahu, žádný člověk, místnost ani zákazník; ven nic nejde.
    'export_company_data' => ['rebuild'],
    // Jen režim řemeslníka (#905): adresa ukazuje na paměť, kterou Bára před ním drží ve firmě tahu.
    'forget_memory' => ['address'],
    // Jen režim řemeslníka (#1631): účet firmy tahu, argument žádný.
    'get_account_overview' => [],
    // Čtecí nástroje režimu `tradesman` (#219) čtou jen kalendář řemeslníka, za kterého parťák
    // jedná; zákazníka (`name`, `person_id`) u `list_visits` určuje řemeslník svou otázkou.
    'get_day_schedule' => ['date'],
    'get_free_time' => ['from', 'to'],
    'get_job_details' => ['job_id'],
    'get_month_schedule' => ['month'],
    // Člověka (`name`, `person_id`) určuje řemeslník svou otázkou (#704).
    'get_person_contact' => ['name', 'person_id'],
    // Čtení šuplíku (#843): adresa, druh a filtry říkají, co číst ve firmě tahu; `person_id` a `job_id`
    // jsou jen filtry, zákazníka tahu neurčují (`TurnTool::person()` vrací `null`).
    'get_record' => ['address'],
    // Režimy hledání v šuplíku (#930) a řemeslníka (#923): druh, míra a filtry; zákazníka ani místnost neurčují.
    'get_total' => ['filters', 'filters.allocation', 'filters.billing_state', 'filters.cost_state', 'filters.currency', 'filters.due_from', 'filters.due_to', 'filters.from', 'filters.job_id', 'filters.person_id', 'filters.to', 'kind', 'measure'],
    'get_week_schedule' => ['date'],
    // Jen režim řemeslníka (#1467): kolik zbývá na práci u zakázky tahu.
    'job_work_balance' => ['job_id'],
    // Jen režim řemeslníka (#1557): účty firmy tahu, argument žádný.
    'list_bank_accounts' => [],
    'list_calendar_entries' => ['from', 'to'],
    // Jen režim řemeslníka (#1633): zařízení řemeslníka, se kterým Bára mluví, argument žádný.
    'list_devices' => [],
    // Jen režim zákazníka (#1919): doklady bez zakázky zákazníka místnosti, argument žádný.
    'list_documents_without_job' => [],
    // Volná okna řemeslníka tahu (#435): zákazník ani řemeslník není argument.
    'list_free_slots' => ['from', 'job_id', 'kind', 'to'],
    'list_jobs' => ['cursor', 'query', 'status'],
    'list_records' => ['cursor', 'filters', 'filters.allocation', 'filters.billing_state', 'filters.cost_state', 'filters.currency', 'filters.document_id', 'filters.due_from', 'filters.due_to', 'filters.from', 'filters.group', 'filters.job_id', 'filters.kind', 'filters.list', 'filters.order', 'filters.person_id', 'filters.role', 'filters.state', 'filters.status', 'filters.subject', 'filters.to', 'kind', 'limit', 'sort'],
    'list_visits' => ['name', 'person_id'],
    // Člověka (`name`, `person_id`) určuje řemeslník svou větou; zbytek je jméno a tvary (#458).
    'name_person' => ['accusative', 'dative', 'display_name', 'gender', 'genitive', 'initial', 'instrumental', 'name', 'person_id', 'short_name', 'vocative'],
    // Jen Hlídač (#1157): text oznámení; subjekt je vždy ten tahu.
    // Jen režim řemeslníka (#299): zakázku ověří kód ve firmě tahu (RLS), záznam `entry_id` čte akce ve firmě tahu; zákazníka ani místnost neurčuje.
    // Připomínka (#300) je čas a opakování záznamu, žádný člověk ani místnost.
    // `person_ids` (#1569) říká, o kom záznam je: lidi ověří kód ve firmě tahu, zákazníka ani místnost neurčují.
    'notebook' => ['entry_id', 'from_quote', 'job_id', 'list', 'person_ids', 'quantity', 'remind_at', 'repeat', 'repeat_day', 'repeat_every', 'state', 'text', 'unit'],
    'notify_tradesman' => ['text'],
    // Jen režim řemeslníka (#1599): zakázku ověří kód ve firmě tahu, zákazníka i místnost karty určí zakázka, ne model.
    // Rozhovor i porada (#1634): přístup patří členovi; v rozhovoru je to řemeslník tahu, v poradě `user_id` aktivního člena
    // firmy tahu ze složky (cizího odmítne akce). Žádný zákazník ani místnost; karta jde do rozhovoru toho člena.
    'offer_access' => ['access', 'text', 'user_id'],
    'offer_appointment' => ['job_id', 'kind', 'parts', 'parts.date', 'parts.from_time', 'parts.to_time', 'said', 'text'],
    // Čtecí nabídka čtyř dvojic jméno a hlas (#1649): bez argumentů.
    'offer_assistant_pairs' => [],
    // Jen režim řemeslníka (#1992): člověka určí volání, místnost jeho zapsaný kontakt, ne model.
    'open_person_room' => ['name', 'person_id'],
    // Jen režim řemeslníka (#1624): měsíc podkladů firmy tahu, žádný člověk, místnost ani zákazník; ven nic nejde.
    'prepare_accountant_pack' => ['month', 'rebuild'],
    // Jen režim řemeslníka (#323): účet řemeslníka tahu, žádný člověk, místnost ani zákazník; karta jde do rozhovoru tahu.
    'propose_account_deletion' => ['with_export'],
    // Jen režim řemeslníka (#1651): krátké jméno, iniciála a pády jména řemeslníka; žádný člověk, místnost ani zákazník, karta jde do rozhovoru tahu.
    'propose_account_name_forms' => ['accusative', 'dative', 'genitive', 'initial', 'instrumental', 'short_name'],
    // Jen režim řemeslníka (#1557, #1558): účet firmy tahu, žádný člověk, místnost ani zákazník; karta jde do rozhovoru tahu.
    'propose_bank_account' => ['account_number', 'make_default', 'operation'],
    // Jen režim řemeslníka (#48): člověka (`name`, `person_id`) určuje řemeslník svou větou jako u `name_person`,
    // zbytek jsou fakturační údaje; místnost ani zákazníka neurčují
    // (`person()` vrací `null`), karta jde do rozhovoru tahu a zapíše až řemeslník po schválení.
    'propose_billing_details' => ['address', 'address.building_number', 'address.city', 'address.country', 'address.postal_code', 'address.street', 'billing_name', 'dic', 'ico', 'name', 'person_id'],
    // Jen Hlídač (#352): termíny srážky jsou ID agregátů ve firmě tahu, žádné ID místnosti; karta jde na subjekt tahu.
    'propose_collision_resolution' => ['appointment_id', 'other_appointment_id', 'other_time', 'other_time.ends_at', 'other_time.starts_at', 'reason'],
    // Jen režim řemeslníka (#1474): údaje vlastní firmy, žádný člověk, místnost ani zákazník; karta jde do rozhovoru tahu.
    'propose_company_details' => ['address', 'address.building_number', 'address.city', 'address.country', 'address.postal_code', 'address.street', 'dic', 'ico', 'name', 'register_ico', 'registry_entry', 'vat_payer'],
    // Jen režim řemeslníka (#54): zakázku ověří kód ve firmě tahu, fakturu hledá jen mezi doklady té zakázky, bez ní mezi
    // doklady zákazníka z `person_id` (#1904); osoba je zákazník dokladů; karta jde do rozhovoru tahu a vystaví až
    // řemeslník po schválení s podpisem.
    'propose_credit_note' => ['corrections', 'corrections.amount', 'corrections.line', 'corrections.quantity', 'document_number', 'job_id', 'person_id', 'reason'],
    // Jen režim řemeslníka (#1633): zařízení řemeslníka tahu, žádný člověk, místnost ani zákazník; karta jde do rozhovoru tahu.
    'propose_device_sign_out' => ['device_id'],
    // Jen režim řemeslníka (#870): adresa, odkud vyjíždí, a místo z nabídky mapy; žádný člověk, místnost ani zákazník, karta jde do rozhovoru tahu.
    'propose_home_base' => ['address', 'place_id'],
    // Jen režim řemeslníka (#1506): zakázku ověří kód ve firmě tahu, bez ní zákazníka (`name`, `person_id`) určí jistě jako
    // `name_person` a vezme jeho jedinou zakázku; osoba je zákazník zakázky z `job_id`, místnost žádná. Platební podmínky
    // (#1513) nikoho neurčují: účet `bank_account_id` je účet firmy tahu. `without_job` (#1880) jen řekne, že faktura je
    // na zákazníka bez zakázky; zákazníka dál určí `name`/`person_id` ve firmě tahu. Upravovanou fakturu `invoice_id` (#1509)
    // čte kód ve firmě tahu (RLS) a osoba je zákazník dokladu; `version` jen hlídá zastaralou úpravu. Přijatou nabídku
    // `quote_id` (#1539) čte kód ve firmě tahu (RLS) a osoba je zákazník zakázky nabídky. Zdroj řádku `lines.cost_id`
    // (#1464), číslo položky jeho účtenky `lines.receipt_item` a údaj o ceně s DPH `lines.unit_price_with_vat` (#1465) čte kód
    // ve firmě tahu a nikoho neurčují.
    'propose_invoice' => ['bank_account_id', 'due_days', 'intent', 'invoice_id', 'job_id', 'lines', 'lines.cost_id', 'lines.name', 'lines.price_list_item_id', 'lines.quantity', 'lines.receipt_item', 'lines.unit', 'lines.unit_price', 'lines.unit_price_with_vat', 'lines.vat_code', 'name', 'payment_method', 'person_id', 'quote_id', 'said', 'version', 'without_job'],
    // Jen režim řemeslníka (#1637): strop doplatku vlastní firmy, žádný člověk, místnost ani zákazník; karta jde do rozhovoru tahu.
    'propose_overage_cap' => ['overage_cap'],
    // Jen režim řemeslníka (#1568): člověka z ID nebo adresy `people/…` čte `PersonTargets::byId` ve firmě tahu, místnost ani
    // zákazníka neurčuje; karta jde do rozhovoru tahu a smaže až řemeslník po schválení s podpisem.
    'propose_person_erasure' => ['person_id'],
    // Jen režim řemeslníka (#1113): oba lidé jsou ID nebo adresy `people/…`, které `PersonTargets::byId` čte ve firmě
    // tahu (cizí firma pod RLS nikoho neurčí, staré ID sloučeného vede na výsledného); místnost ani zákazníka neurčují
    // (`person()` vrací `null`), karta jde do rozhovoru tahu a sloučí až řemeslník po schválení.
    'propose_person_merge' => ['from_person_id', 'into_person_id'],
    // Místnost je subjekt tahu (#478); `clues` jsou jen vodítko pro kontrolu stranou.
    'propose_room_assignment' => ['clues'],
    // Jen režim řemeslníka (#261): člověka nebo zakázku rozsahu ověří kód ve firmě tahu; návrh jde do jeho rozhovoru.
    // `params.area` a `params.level` jsou oblast a úroveň dohody o samostatnosti (#1446); oblast ověří kód proti registru oblastí.
    // `params.mode`, `params.about` a `params.initiated_only` jsou hodnota, oblast a zúžení dohody o komunikaci (#2537); oblast ověří kód proti registru oblastí.
    // `params.activity` a `params.enabled` jsou činnost a její zapnutí (#2538); činnost ověří kód proti registru činností.
    // `params.show_first` je jen ano/ne dohody o odpovědích zákazníkům (#1446).
    'propose_rule' => ['about_price_or_discount', 'also', 'also.kind', 'also.params', 'also.scope', 'also.scope_id', 'also.sentence', 'also.supersedes', 'basis', 'change', 'evidence', 'kind', 'params', 'params.about', 'params.activity', 'params.area', 'params.enabled', 'params.evening', 'params.forbids', 'params.initiated_only', 'params.level', 'params.mode', 'params.morning', 'params.show_first', 'params.topic', 'scope', 'scope_id', 'scopes', 'scopes.scope', 'scopes.scope_id', 'sentence', 'supersedes'],
    // Jen režim řemeslníka (#305): obor je klíč šablony dohod, žádný člověk, místnost ani zákazník; karta jde do rozhovoru tahu.
    'propose_rule_templates' => ['trade'],
    // Jen režim řemeslníka (#56): šablona zprávy a její znění pro firmu; žádný člověk, místnost ani zákazník, karta jde do rozhovoru tahu.
    'propose_template_wording' => ['template_id', 'text'],
    // Jen režim řemeslníka (#307): obor a region firmy, žádný člověk, místnost ani zákazník; karta jde do rozhovoru tahu.
    'propose_trade_and_region' => ['region', 'trade'],
    // Jen režim řemeslníka (#1646): tykání, nebo vykání; žádný člověk, místnost ani zákazník, karta jde do rozhovoru tahu.
    'propose_tradesman_address' => ['address'],
    // Jen režim řemeslníka (#1651): oslovení v rozhovoru; žádný člověk, místnost ani zákazník, karta jde do rozhovoru tahu.
    'propose_tradesman_salutation' => ['salutation'],
    // Jen režim řemeslníka (#1644): dny a časy pracovní doby; žádný člověk, místnost ani zákazník, karta jde do rozhovoru tahu.
    'propose_working_hours' => ['days', 'days.day', 'days.ranges', 'days.ranges.from', 'days.ranges.to', 'scope'],
    // Jen režim řemeslníka (#2284): soubor i člověk jsou z firmy tahu (RLS), nástroj jen čte a nikomu nepíše.
    'read_file' => ['file_id', 'name', 'person_id'],
    // Jen režim řemeslníka (#63): soubor je z firmy tahu (RLS), místnost ani zákazníka neurčuje.
    'read_price_list' => ['file_id', 'price_basis', 'vat_code'],
    // Jen režim řemeslníka (#504): fotka je soubor firmy tahu (RLS), ne místnost ani zákazník; zakázku ověří kód ve firmě tahu.
    'read_receipt' => ['cost_id', 'file_id', 'job_id', 'mode'],
    'record_absence' => ['appointments_decided', 'first_day', 'return_date'],
    // Jen režim řemeslníka (#1599): zakázku ověří kód ve firmě tahu, zákazníka určí zakázka; místnost neurčuje.
    'record_agreed_appointment' => ['appointment_id', 'job_id', 'kind', 'parts', 'parts.date', 'parts.from_time', 'parts.to_time', 'said'],
    // Jen režim řemeslníka (#1913): termín ověří kód ve firmě tahu, zákazníka určí termín; místnost neurčuje.
    'record_agreed_reschedule' => ['appointment_id', 'parts', 'parts.date', 'parts.from_time', 'parts.to_time', 'said'],
    'record_busy_time' => ['all_day', 'appointments_decided', 'date', 'from_time', 'to_time'],
    'record_cost' => ['currency', 'description', 'job_id', 'overhead', 'purchased_on', 'total'],
    // Jen režim řemeslníka (#52): zakázku ověří kód ve firmě tahu, doklad hledá jen mezi doklady té zakázky, bez ní mezi
    // doklady zákazníka z `person_id` (#1904); osoba je zákazník dokladů.
    'record_payment' => ['amount', 'another_instalment', 'document_number', 'job_id', 'person_id'],
    'record_payment_on_answer' => ['amount', 'card_id', 'document_number', 'job_id', 'person_id'],
    // Jen režim řemeslníka (#1563, #1566): existujícího člověka (`person_id`) čte kód ve firmě tahu jako `name_person`, nový je
    // jméno, druh, role, kontakt a tvary, `operation` je zápis nebo odebrání kontaktu; místnost ani zákazníka neurčují (`person()` vrací `null`).
    'record_person' => ['accusative', 'dative', 'email', 'gender', 'genitive', 'initial', 'instrumental', 'kind', 'name', 'new_person', 'operation', 'person_id', 'phone', 'preferred_channel', 'role', 'short_name'],
    // Zákazníka dává místnost tahu (#1038); model říká jen, jestli zákaz zapsat, nebo zrušit.
    'refuse_contact' => ['refused'],
    // Jen režim zákazník (#1564): člověk je zákazník místnosti tahu, argumenty jsou jen fakturační údaje.
    'relay_billing_details' => ['address', 'address.building_number', 'address.city', 'address.country', 'address.postal_code', 'address.street', 'billing_name', 'dic', 'ico'],
    'relay_customer_note' => ['about_money', 'text'],
    // Jen režim řemeslníka (#872): člověka a zakázku dohledá kód ve firmě tahu, řemeslník je ten, s kým Bára mluví.
    'remember' => ['about_money', 'affects_customer_or_money', 'job_id', 'kind', 'name', 'origin', 'person_id', 'replaces', 'subject', 'text'],
    // Jen režim řemeslníka (#53): fakturu ověří kód ve firmě tahu, zákazníka a jeho místnost určí faktura, ne model.
    'remind_invoice' => ['document_id', 'show_first'],
    // Tvrzení odkazují na scénář firmy (`topic_id`), ne na místnost; příjemce dává tah (#623).
    'reply_customer' => ['channel', 'claims', 'text', 'waiting_reply_stands'],
    // Jen režim řemeslníka (#1601): termín ověří kód ve firmě tahu, zákazníka i místnost karty určí termín, ne model.
    'reschedule_appointment' => ['appointment_id', 'parts', 'parts.date', 'parts.from_time', 'parts.to_time', 'said', 'text'],
    // Jen režim řemeslníka (#1512): doklad ověří kód ve firmě tahu, osoba je zákazník dokladu, kanál jen z registru; místnost žádná.
    'resend_document' => ['channel', 'document_id'],
    // Jen Hlídač (#199): `message_id` najde kód jen v místnosti tahu a jen nad čekajícím úsudkem; zákazníka dává místnost.
    'resend_message' => ['message_id'],
    // Jen režim řemeslníka (#525): položka ceníku firmy tahu, žádný člověk, místnost ani zákazník; karta jde do rozhovoru tahu.
    'retire_price_list_item' => ['price_list_item_id'],
    // Jen režim řemeslníka (#52 část C): zakázku ověří kód ve firmě tahu, platbu hledá jen mezi platbami jejích dokladů, bez ní
    // mezi platbami dokladů zákazníka z `person_id` (#1904); karta jde na subjekt tahu.
    'reverse_payment' => ['document_number', 'job_id', 'payment_id', 'person_id'],
    // Jen Hlídač (#1092): čas a důvod rozhodnutí; subjekt je vždy ten tahu.
    'revisit_at' => ['reason', 'when'],
    // Jen režim řemeslníka (#1634): přístup řemeslníka tahu nebo firmy, žádný člověk ani místnost; vypne se hned na jeho slova.
    'revoke_access' => ['access', 'said'],
    'save_customer_contact' => ['corrects_name', 'email', 'name', 'phone', 'preferred_channel'],
    // Zakázku ověřuje kód proti otevřeným zakázkám zákazníka místnosti (#866); `title` je název nové poptávky.
    'save_job_address' => ['address', 'job_id', 'place_id', 'title'],
    // Jen režim řemeslníka (#48): IČO nebo jméno firmy jde do registru firem, s firmou tahu ani místností nesouvisí.
    'search_business_register' => ['ico', 'name'],
    'search_records' => ['from', 'job_id', 'kinds', 'limit', 'person_id', 'query', 'to'],
    // Jen režim řemeslníka (#1626): účetní ověří kód mezi lidmi s rolí účetní ve firmě tahu; zákazníka ani místnost neurčuje.
    'send_accountant_pack' => ['month', 'person_id', 'rebuild'],
    // Jen Hlídač (#227): šablona a ID záznamů k tvrzením; místnost a zákazník jsou ze složky subjektu tahu. Odkaz na dohodu
    // (#1219) ověří kód proti dohodám, které Bára k subjektu karty dostává ve složce; místnost neurčuje.
    'send_customer_template' => ['agreement_id', 'claims', 'claims.id', 'claims.kind', 'template_id'],
    // Jen režim řemeslníka (#1531): nabídku ověří kód ve firmě tahu, osoba je zákazník její zakázky, místnost žádná.
    'send_quote' => ['quote_id'],
    // Jen režim zákazník (#1962): zakázku ověří kód proti otevřeným zakázkám zákazníka místnosti, zákazníka a místnost dává tah.
    'send_quote_acceptance_link' => ['job_id'],
    // Jen navazující tah zákazníka (#827): co řemeslník chce, posoudí Bára z jeho slov; důvod jen z výčtu, „už odešlo“ ověří
    // kód v místnosti tahu (#1993).
    'skip_customer_reply' => ['reason'],
    'stay_silent' => ['reason'],
    'suggest_other_time' => ['chosen_by', 'parts', 'parts.ends_at', 'parts.starts_at'],
    // Jen režim zákazník (#1197): zakázku ověřuje kód proti otevřeným zakázkám zákazníka místnosti jako `save_job_address`.
    'update_enquiry_brief' => ['about', 'job_id', 'open'],
    // Řemeslník a Hlídač (#1197 část 2B): zakázku ověřuje kód proti zakázkám firmy, osoba je zákazník zakázky, místnost žádná.
    // Jen režim řemeslníka (#1575): zakázku ověří kód ve firmě tahu (RLS), zákazníka dává zakázka, ne model; místnost neurčuje.
    'update_job' => ['address', 'job_id', 'place_id', 'title'],
    'update_job_brief' => ['about', 'job_id', 'open', 'side'],
    // Jen režim řemeslníka (#1567, odebrání kartou #1922): zakázku ověří kód ve firmě tahu, bez ní zákazníka (`name`, `person_id`) určí jistě a vezme
    // jeho jedinou otevřenou zakázku; kontaktní osobu `contact_person_id` čte `PersonTargets::byId` ve firmě tahu. Osoba je
    // zákazník zakázky, kterou volání určí (z `job_id`, nebo jediná otevřená zakázka zákazníka), místnost žádná.
    'update_job_contact' => ['contact_person_id', 'job_id', 'name', 'operation', 'person_id'],
    // Jen porada Hlídače (#263): druh a ID člověka (místnost) nebo zakázky, nad kterými se má zamyslet jejich vlastní tah.
    // Je to jediný nástroj, kde model subjekt jmenuje; kód ověří, že je ve firmě tahu, a nic neposílá (třída rizika Free).
    'wake_subject' => ['subject_id', 'subject_type'],
    // Zákazníka a místnost dává tah; začátek a zakázka ověřená proti otevřeným zakázkám zákazníka jen vyberou jeho čekající žádost (#1210).
    'withdraw_held_time' => ['job_id', 'starts_at'],
    // Jen Hlídač (#199): jako `resend_message`; `reason` jde jen do deníku.
    'withdraw_message' => ['message_id', 'reason'],
    // Jen Hlídač (#1171): stáhne jen kartu z myšlení ve firmě tahu, `note` je věta pro řemeslníka do rozhovoru.
    'withdraw_own_proposal' => ['note', 'proposal_id'],
    // Jen režim řemeslníka (#762): stáhne jen kartu z tahu téhož rozhovoru, důvod se neukládá.
    'withdraw_proposal' => ['proposal_id'],
    // Jen režim řemeslníka (#1541): nabídku ověří kód ve firmě tahu, osoba je zákazník její zakázky, místnost žádná.
    'withdraw_quote' => ['quote_id'],
    // Jen Hlídač (#1281): vlastní text bez tvrzení; místnost a zákazník jsou ze složky subjektu tahu. Oblast (#260) jen
    // označí, čeho se text týká; kód ji ověří proti seznamu oblastí. Kanál (#1592) jen z nabídky kanálů člověka. Odkaz na
    // dohodu (#1219) jako u šablony.
    // `paper_id` (#2288) ověří kód ve firmě tahu a dokument musí patřit příjemci, kterého určilo volání; příjemce sám neurčuje.
    'write_customer' => ['agreement_id', 'channel', 'job_id', 'name', 'paper_id', 'person_id', 'resend', 'room_id', 'show_first', 'text', 'times', 'times.date', 'times.time', 'topic'],
];

/**
 * Cesty vlastností schématu (`parts.starts_at` = vlastnost položky seznamu `parts`), seřazené.
 *
 * @param  array<string, mixed>  $schema
 * @return list<string>
 */
function argumentPaths(array $schema, string $prefix = ''): array
{
    $paths = [];
    foreach ($schema['properties'] ?? [] as $name => $property) {
        $paths[] = $prefix.$name;
        array_push($paths, ...argumentPaths($property['items'] ?? $property, $prefix.$name.'.'));
    }
    sort($paths);

    return $paths;
}

/**
 * Nástroje dokladů (#1904) a dokumentu (#2286) bez zakázky: režim řemeslníka nebo Hlídač (zápis platby z odpovědi na kartu, #2057), místnost žádná.
 * Zákazníkem je vlastník dokladů ověřený kódem ve firmě tahu, zakázka z `job_id`, nebo bez ní člověk z `person_id`
 * (`draft_paper` i jistě určený člověk z `name`); strop dohod tak platí pro zákazníka dokladu.
 */
const DOCUMENT_OWNER_TOOLS = ['draft_paper', 'propose_credit_note', 'record_payment', 'record_payment_on_answer'];

function roomTurn(Company $company, string $room): AssistantTurn
{
    return new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Customer, RoomTurnSubject::NAME, $room, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
}

it('argumenty nástrojů v1 jsou připnuté a žádný neurčuje místnost', function () {
    $tools = app(TurnTools::class)->all();
    $arguments = array_combine(
        array_map(fn (TurnTool $tool) => $tool->name(), $tools),
        array_map(fn (TurnTool $tool) => argumentPaths(json_decode($tool->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR)), $tools),
    );
    ksort($arguments);

    expect($arguments)->toBe(TOOL_ARGUMENTS);
});

it('kód nástrojů čte z argumentů modelu jen připnuté argumenty', function () {
    $read = [];
    foreach (File::allFiles(app_path('Domain/Assistant/Tools')) as $file) {
        // Strukturovaný přístup k poli argumentů v kódu (`input['…']`), ne přirozený jazyk.
        preg_match_all("/input\\['([a-z_]+)'\\]/", $file->getContents(), $matches);
        array_push($read, ...$matches[1]);
    }
    $pinned = array_merge(...array_values(TOOL_ARGUMENTS));

    expect($read)->not->toBe([])
        ->and(array_values(array_unique(array_diff($read, $pinned))))->toBe([]);
});

it('argumenty navíc (jiná místnost, zpráva, zákazník) zákazníka nástroje nezmění: je z místnosti tahu', function () {
    $a = Companies::create('Hájek instalatérství');
    $ours = Rooms::sms($a, '+420777123456', 'Dobrý den.');
    $other = Rooms::sms($a, '+420602111222', 'Dobrý den.');
    $anonymous = Rooms::sms($a, null, 'Dobrý den.');
    $foreign = [
        'room_id' => $other->roomId, 'subject_id' => $other->roomId, 'message_id' => $other->messageId,
        'customer_id' => $other->senderPersonId, 'person_id' => $other->senderPersonId,
    ];

    foreach ([$ours, $anonymous] as $room) {
        $turn = roomTurn($a, (string) $room->roomId);
        foreach (app(TurnTools::class)->all() as $tool) {
            $clean = $tool->person(new ToolCall('call_clean', $tool->name(), '{}'), $turn);
            $withForeign = $tool->person(new ToolCall('call_foreign', $tool->name(), json_encode($foreign, JSON_THROW_ON_ERROR)), $turn);

            $ownsDocuments = in_array($tool->name(), DOCUMENT_OWNER_TOOLS, true);

            expect($withForeign)->toBe($ownsDocuments ? $other->senderPersonId : $clean, $tool->name())
                ->and($clean)->toBeIn([null, $room->senderPersonId]);
            // Výjimka je bezpečná jen mimo režim zákazníka: zákazník nástroj s cizím person_id nikdy nedostane.
            if ($ownsDocuments) {
                expect($tool->modes())->not->toContain(AssistantMode::Customer, $tool->name());
            }
        }
    }
});
