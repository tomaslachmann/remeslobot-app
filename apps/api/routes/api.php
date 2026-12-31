<?php

use App\Domain\Users\Methods\SignInMethods;
use App\Http\Controllers\AccessGrants\AccessGrantController;
use App\Http\Controllers\Account\AccountDeletionController;
use App\Http\Controllers\Auth\EmailCodeController;
use App\Http\Controllers\Auth\NonceController;
use App\Http\Controllers\Auth\PhoneCodeController;
use App\Http\Controllers\Auth\SignInController;
use App\Http\Controllers\Auth\SignOutController;
use App\Http\Controllers\Calendar\Appointment\AppointmentDetailController;
use App\Http\Controllers\Calendar\Window\WindowBusyTimeController;
use App\Http\Controllers\Calendar\Window\WindowDetailController;
use App\Http\Controllers\Company\AccountOverviewController;
use App\Http\Controllers\Company\BusinessRegisterController;
use App\Http\Controllers\Company\CompanyDetailsController;
use App\Http\Controllers\Company\MemberSettingsController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\Contacts\ContactController;
use App\Http\Controllers\Conversation\ConversationController;
use App\Http\Controllers\CustomerPortal\PortalLinkController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\Devices\DevicesController;
use App\Http\Controllers\Dictation\DictationController;
use App\Http\Controllers\Documents\DocumentPdfController;
use App\Http\Controllers\Documents\DocumentStoryController;
use App\Http\Controllers\Drawer\DrawerAgreementsController;
use App\Http\Controllers\Drawer\DrawerController;
use App\Http\Controllers\Drawer\DrawerDaysController;
use App\Http\Controllers\Drawer\DrawerMoneyController;
use App\Http\Controllers\Drawer\DrawerNotebookController;
use App\Http\Controllers\Drawer\DrawerRecordsController;
use App\Http\Controllers\Drawer\DrawerSearchController;
use App\Http\Controllers\Drawer\DrawerStepsController;
use App\Http\Controllers\Exports\ExportController;
use App\Http\Controllers\Files\FileContentController;
use App\Http\Controllers\HandoverProtocols\HandoverProtocolController;
use App\Http\Controllers\HandoverProtocols\HandoverProtocolPdfController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\LegalDocumentsController;
use App\Http\Controllers\Me\DocumentViewController;
use App\Http\Controllers\Me\NameFormsController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\Memories\MemoryController;
use App\Http\Controllers\MyIdentityController;
use App\Http\Controllers\Papers\PaperFileController;
use App\Http\Controllers\Papers\PaperPdfController;
use App\Http\Controllers\Proposals\CardLinesController;
use App\Http\Controllers\Proposals\ProposalController;
use App\Http\Controllers\Quotes\QuotePdfController;
use App\Http\Controllers\Rooms\PersonRoomController;
use App\Http\Controllers\Rooms\RoomAssignmentController;
use App\Http\Controllers\Rooms\RoomController;
use App\Http\Controllers\Webhooks\InboundEmailController;
use App\Http\Controllers\Webhooks\SesEventController;
use App\Http\Controllers\Webhooks\SubscriptionPaymentController;
use App\Http\Controllers\Webhooks\VonageInboundMessageController;
use App\Http\Controllers\Webhooks\VonageMessageStatusController;
use App\Http\Middleware\Webhooks\VerifyInboundEmail;
use App\Http\Middleware\Webhooks\VerifyPaymentSignature;
use App\Http\Middleware\Webhooks\VerifySnsSignature;
use App\Http\RateLimits;
use App\Http\Requests\Rooms\WriteRoomMessageRequest;
use Illuminate\Support\Facades\Route;

// Zápisové routy volané z mobilu nesou `idempotent` (#170, #414): bez klíče z telefonu 422, opakování
// se stejným klíčem akci neprovede znovu. Výjimky se zdůvodněním hlídá tests/Arch/IdempotentWritesTest.php.
Route::get('/health', HealthController::class)->name('health');
// Před registrací, tedy bez přihlášení (#179).
Route::get('/legal-documents', LegalDocumentsController::class)->name('legal-documents');

// Limity přihlášení běží před middlewarem `user`, tedy mimo transakci požadavku (#13).
$methods = app(SignInMethods::class)->names();
Route::post('/auth/phone/code', PhoneCodeController::class)->middleware('throttle:'.RateLimits::SIGN_IN_CODE)->name('auth.phone.code');
Route::post('/auth/email/code', [EmailCodeController::class, 'send'])->middleware('throttle:'.RateLimits::EMAIL_CODE)->name('auth.email.code');
Route::post('/auth/email/confirm', [EmailCodeController::class, 'confirm'])->middleware('throttle:'.RateLimits::SIGN_IN)->name('auth.email.confirm');
Route::post('/auth/nonce', NonceController::class)->middleware('throttle:'.RateLimits::SIGN_IN)->name('auth.nonce');
Route::post('/auth/{method}', SignInController::class)->whereIn('method', $methods)->middleware('throttle:'.RateLimits::SIGN_IN)->name('auth.sign-in');
Route::post('/me/identities/{method}', MyIdentityController::class)->whereIn('method', $methods)
    ->middleware(['throttle:'.RateLimits::SIGN_IN, 'user'])->name('me.identities');

Route::middleware('user')->group(function () {
    Route::delete('/auth/token', SignOutController::class)->name('auth.sign-out');
    Route::get('/me', MeController::class)->name('me');
    // Jak se o uživateli mluví (#1060): pády jména navrhne model, řemeslník je opraví v Nastavení.
    Route::get('/me/name-forms', [NameFormsController::class, 'show'])->name('me.name-forms.show');
    Route::put('/me/name-forms', [NameFormsController::class, 'update'])->middleware('idempotent')->name('me.name-forms.update');
    // Otevření dokumentu k přečtení po registraci (#342), například informace o zpracování údajů.
    Route::post('/me/document-views', DocumentViewController::class)->middleware('idempotent')->name('me.document-views');
    Route::put('/devices/{device}', DeviceController::class)->whereUuid('device')->middleware('idempotent')->name('devices.update');
    // Zařízení uživatele a odhlášení jiného s podpisem (#515); vlastní zařízení odhlašuje `DELETE /auth/token`.
    Route::get('/devices', [DevicesController::class, 'index'])->name('devices.index');
    Route::post('/devices/{device}/sign-out', [DevicesController::class, 'signOut'])->whereUuid('device')->middleware('idempotent')->name('devices.sign-out');

    Route::middleware('company')->group(function () {
        Route::get('/companies/{company}/calendar/appointments/{appointment}', AppointmentDetailController::class)->whereUuid(['company', 'appointment'])->name('companies.calendar.appointment');
        Route::get('/companies/{company}/calendar/window', WindowDetailController::class)->whereUuid('company')->name('companies.calendar.window');
        Route::post('/companies/{company}/calendar/window/busy-time', WindowBusyTimeController::class)->whereUuid('company')->middleware('idempotent')->name('companies.calendar.window.busy-time');

        Route::put('/companies/{company}/contacts/privacy', [ContactController::class, 'privacy'])->whereUuid('company')->middleware('idempotent')->name('contacts.privacy');
        Route::get('/companies/{company}/contacts/questions', [ContactController::class, 'questions'])->whereUuid('company')->name('contacts.questions');
        Route::put('/companies/{company}/contacts/questions/{person}', [ContactController::class, 'answer'])->whereUuid(['company', 'person'])->middleware('idempotent')->name('contacts.answer');
        Route::get('/companies/{company}/contacts/key', [ContactController::class, 'key'])->whereUuid('company')->name('contacts.key');
        Route::get('/companies/{company}/contacts', [ContactController::class, 'state'])->whereUuid('company')->name('contacts.state');
        Route::put('/companies/{company}/contacts', [ContactController::class, 'sync'])->whereUuid('company')->middleware('idempotent')->name('contacts.sync');
        // Přístupy (#77): stav druhů, udělení, „Teď ne“ a odebrání.
        Route::get('/companies/{company}/access-grants', [AccessGrantController::class, 'index'])->whereUuid('company')->name('companies.access-grants.index');
        Route::put('/companies/{company}/access-grants/{kind}/grant', [AccessGrantController::class, 'grant'])->whereUuid('company')
            ->middleware('idempotent')->name('companies.access-grants.grant');
        Route::put('/companies/{company}/access-grants/{kind}/decline', [AccessGrantController::class, 'decline'])->whereUuid('company')
            ->middleware('idempotent')->name('companies.access-grants.decline');
        Route::delete('/companies/{company}/access-grants/{kind}', [AccessGrantController::class, 'revoke'])->whereUuid('company')
            ->middleware('idempotent')->name('companies.access-grants.revoke');
        Route::get('/companies/{company}', [CompanyController::class, 'show'])->whereUuid('company')->name('companies.show');
        // Nastavení firmy a člena pro aplikaci (#1648); zápisy jdou jen přes Báru.
        Route::get('/companies/{company}/settings', MemberSettingsController::class)->whereUuid('company')->name('companies.settings');
        // Přehled účtu (#1630): tarif, minuty, útrata modelu, stav firmy; jen čtení.
        Route::get('/companies/{company}/account', AccountOverviewController::class)->whereUuid('company')->name('companies.account');
        // Údaje firmy (#74), pro obrazovky i seznámení (#75).
        Route::get('/companies/{company}/details', [CompanyDetailsController::class, 'show'])->whereUuid('company')->name('companies.details.show');
        Route::put('/companies/{company}/details', [CompanyDetailsController::class, 'update'])->whereUuid('company')
            ->middleware('idempotent')->name('companies.details.update');
        // Rozhovor přihlášeného uživatele s parťákem (#218).
        Route::get('/companies/{company}/conversation/day', [ConversationController::class, 'day'])->whereUuid('company')->name('companies.conversation.day');
        Route::get('/companies/{company}/conversation/entries', [ConversationController::class, 'entries'])->whereUuid('company')->name('companies.conversation.entries');
        Route::put('/companies/{company}/conversation/messages/{entry}', [ConversationController::class, 'message'])->whereUuid(['company', 'entry'])
            ->name('companies.conversation.messages.put');
        // Co přečíst nahlas z uložené odpovědi (#2446); ptá se služba `voice` pod tokenem řemeslníka.
        Route::get('/companies/{company}/conversation/entries/{entry}/speech', [ConversationController::class, 'speech'])->whereUuid(['company', 'entry'])
            ->name('companies.conversation.entries.speech');
        // Minule v rozhovoru (#220): od kterého záznamu mluví věta o změnách.
        Route::put('/companies/{company}/conversation/seen', [ConversationController::class, 'seen'])->whereUuid('company')
            ->middleware('idempotent')->name('companies.conversation.seen');
        // Vstup do šuplíku (#287): poslední dny a přihrádky v pevném pořadí.
        Route::get('/companies/{company}/drawer', [DrawerController::class, 'show'])->whereUuid('company')->name('companies.drawer.show');
        // Obsah přihrádek (#912): výpis záznamů druhu a celý záznam, obojí přes registr druhů.
        Route::get('/companies/{company}/drawer/records', [DrawerRecordsController::class, 'index'])->whereUuid('company')->name('companies.drawer.records.index');
        Route::get('/companies/{company}/drawer/records/jobs/{job}', [DrawerRecordsController::class, 'job'])->whereUuid(['company', 'job'])
            ->name('companies.drawer.records.jobs.show');
        Route::get('/companies/{company}/drawer/records/people/{person}', [DrawerRecordsController::class, 'person'])->whereUuid(['company', 'person'])
            ->name('companies.drawer.records.people.show');
        Route::get('/companies/{company}/drawer/records/invoices/{invoice}', [DrawerRecordsController::class, 'invoice'])->whereUuid(['company', 'invoice'])
            ->name('companies.drawer.records.invoices.show');
        Route::get('/companies/{company}/drawer/records/quotes/{quote}', [DrawerRecordsController::class, 'quote'])->whereUuid(['company', 'quote'])
            ->name('companies.drawer.records.quotes.show');
        // Přihrádka Dny (#290): dny s věcmi a detail dne.
        Route::get('/companies/{company}/drawer/days', [DrawerDaysController::class, 'index'])->whereUuid('company')->name('companies.drawer.days.index');
        Route::get('/companies/{company}/drawer/days/{date}', [DrawerDaysController::class, 'show'])->whereUuid('company')->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')
            ->name('companies.drawer.days.show');
        // Přihrádka Co udělala Bára (#291): deník kroků parťáka.
        Route::get('/companies/{company}/drawer/steps', [DrawerStepsController::class, 'index'])->whereUuid('company')->name('companies.drawer.steps.index');
        Route::get('/companies/{company}/drawer/steps/silence', [DrawerStepsController::class, 'silence'])->whereUuid('company')->name('companies.drawer.steps.silence');
        // Vrácení kroku deníku (#1549): kroky nákladů; zpráva zákazníkovi se vrací v místnosti.
        Route::post('/companies/{company}/drawer/steps/{step}/undo', [DrawerStepsController::class, 'undo'])->whereUuid(['company', 'step'])
            ->middleware('idempotent')->name('companies.drawer.steps.undo');
        // Přihrádka Dohody (#295): pět oddílů v pevném pořadí.
        Route::get('/companies/{company}/drawer/agreements', [DrawerAgreementsController::class, 'show'])->whereUuid('company')->name('companies.drawer.agreements.show');
        Route::get('/companies/{company}/drawer/agreements/{version}/ending', [DrawerAgreementsController::class, 'ending'])->whereUuid(['company', 'version'])
            ->name('companies.drawer.agreements.ending');
        Route::post('/companies/{company}/drawer/agreements/{version}/end', [DrawerAgreementsController::class, 'end'])->whereUuid(['company', 'version'])
            ->middleware('idempotent')->name('companies.drawer.agreements.end');
        // Přihrádka Peníze (#293): souhrn měsíce, kdo dluží a naposledy zaplaceno.
        Route::get('/companies/{company}/drawer/money', [DrawerMoneyController::class, 'show'])->whereUuid('company')->name('companies.drawer.money.show');
        // Přihrádka Zápisník (#1584): seznamy věcí a odškrtnutí ťuknutím.
        Route::get('/companies/{company}/drawer/notebook', [DrawerNotebookController::class, 'show'])->whereUuid('company')->name('companies.drawer.notebook.show');
        Route::put('/companies/{company}/drawer/notebook/entries/{entry}/state', [DrawerNotebookController::class, 'state'])->whereUuid(['company', 'entry'])
            ->middleware('idempotent')->name('companies.drawer.notebook.entries.state');
        // Hledání ze Šuplíku (#848): řemeslník se zeptá Báry z lišty a čte, kde hledá a co odpověděla.
        Route::post('/companies/{company}/drawer/searches', [DrawerSearchController::class, 'start'])->whereUuid('company')
            ->middleware('idempotent')->name('companies.drawer.searches.start');
        Route::get('/companies/{company}/drawer/searches/{search}', [DrawerSearchController::class, 'show'])->whereUuid(['company', 'search'])
            ->name('companies.drawer.searches.show');
        Route::post('/companies/{company}/drawer/searches/{search}/cancel', [DrawerSearchController::class, 'cancel'])->whereUuid(['company', 'search'])
            ->middleware('idempotent')->name('companies.drawer.searches.cancel');
        // Vrácení toho, co se Bára naučila (#286): zapomene paměť, kterou řemeslník vidí.
        Route::post('/companies/{company}/memories/{memory}/forget', [MemoryController::class, 'forget'])->whereUuid(['company', 'memory'])
            ->middleware('idempotent')->name('companies.memories.forget');
        // Místnost se zákazníkem v aplikaci (#183): hlavička a historie s autorem a kanálem.
        Route::get('/companies/{company}/rooms/{room}', [RoomController::class, 'show'])->whereUuid(['company', 'room'])->name('companies.rooms.show');
        Route::get('/companies/{company}/rooms/{room}/messages', [RoomController::class, 'messages'])->whereUuid(['company', 'room'])
            ->name('companies.rooms.messages');
        Route::get('/companies/{company}/rooms/{room}/assignment/people', [RoomAssignmentController::class, 'people'])->whereUuid(['company', 'room'])
            ->name('companies.rooms.assignment.people');
        Route::post('/companies/{company}/rooms/{room}/assignment/people', [RoomAssignmentController::class, 'createPerson'])->whereUuid(['company', 'room'])
            ->middleware('idempotent')->name('companies.rooms.assignment.people.create');
        Route::post('/companies/{company}/rooms/{room}/assignment', [RoomAssignmentController::class, 'assign'])->whereUuid(['company', 'room'])
            ->middleware('idempotent')->name('companies.rooms.assignment');
        Route::get('/companies/{company}/rooms/{room}/assignment', [RoomAssignmentController::class, 'preview'])->whereUuid(['company', 'room'])
            ->name('companies.rooms.assignment.preview');
        Route::delete('/companies/{company}/rooms/{room}/assignment', [RoomAssignmentController::class, 'unassign'])->whereUuid(['company', 'room'])
            ->middleware('idempotent')->name('companies.rooms.assignment.delete');
        // Napsat člověku (#1992): místnost člověka s kontaktem, která se při prvním otevření založí.
        Route::post('/companies/{company}/people/{person}/room', [PersonRoomController::class, 'open'])->whereUuid(['company', 'person'])
            ->middleware('idempotent')->name('companies.people.room.open');
        // Píšu sám (#180): řemeslník napíše zákazníkovi do místnosti sám, beze změny a bez parťáka.
        Route::post('/companies/{company}/rooms/{room}/messages', [RoomController::class, 'write'])->whereUuid(['company', 'room'])
            ->middleware('idempotent')->name(WriteRoomMessageRequest::ROUTE);
        // Vrátit (#464): řemeslník zastaví čekající odchozí zprávu dřív, než odejde.
        Route::post('/companies/{company}/rooms/{room}/messages/{message}/undo', [RoomController::class, 'undo'])->whereUuid(['company', 'room', 'message'])
            ->middleware('idempotent')->name('companies.rooms.messages.undo');
        // Mluvím jen já (#182): řemeslník zapne nebo vypne, že parťák zákazníkovi sám neodpovídá.
        Route::put('/companies/{company}/rooms/{room}/reply-mode', [RoomController::class, 'replyMode'])->whereUuid(['company', 'room'])
            ->middleware('idempotent')->name('companies.rooms.reply-mode.update');
        // Návrhy parťáka pro mobil (#170).
        Route::get('/companies/{company}/proposals', [ProposalController::class, 'index'])->whereUuid('company')->name('companies.proposals.index');
        // Karta dohod po odškrtnutí a odpovědích na střety (#2538).
        Route::get('/companies/{company}/proposals/{proposal}/preview', [ProposalController::class, 'preview'])->whereUuid(['company', 'proposal'])->name('companies.proposals.preview');
        Route::post('/companies/{company}/proposals/{proposal}/answer', [ProposalController::class, 'answer'])->whereUuid(['company', 'proposal'])
            ->middleware('idempotent')->name('companies.proposals.answer');
        Route::post('/companies/{company}/proposals/{proposal}/confirm-cancel', [ProposalController::class, 'confirmCancel'])->whereUuid(['company', 'proposal'])
            ->middleware('idempotent')->name('companies.proposals.confirm-cancel');
        // Úprava položek konceptu přímo na kartě (#1490): modul podle příkazu karty, karta se nahradí novou.
        Route::put('/companies/{company}/proposals/{proposal}/lines', [CardLinesController::class, 'update'])->whereUuid(['company', 'proposal'])
            ->middleware('idempotent')->name('companies.proposals.lines.update');
        // PDF vystaveného dokladu (#1453): uložený soubor z renderu po vystavení.
        Route::get('/companies/{company}/documents/{document}/pdf', DocumentPdfController::class)->whereUuid(['company', 'document'])
            ->name('companies.documents.pdf');
        Route::get('/companies/{company}/quote-revisions/{revision}/pdf', QuotePdfController::class)->whereUuid(['company', 'revision'])
            ->name('companies.quote-revisions.pdf');
        // PDF podepsaného předávacího protokolu (#1952): uložený soubor z renderu po podpisu.
        Route::get('/companies/{company}/handover-protocols/{protocol}/pdf', HandoverProtocolPdfController::class)->whereUuid(['company', 'protocol'])
            ->name('companies.handover-protocols.pdf');
        Route::get('/companies/{company}/papers/{paper}/pdf', PaperPdfController::class)->whereUuid(['company', 'paper'])
            ->name('companies.papers.pdf');
        // Obsah uloženého souboru firmy (#1548): fotka účtenky i jiný soubor, jedna adresa pro všechny.
        Route::get('/companies/{company}/files/{file}', FileContentController::class)->whereUuid(['company', 'file'])
            ->name('companies.files.show');
        // Dokument v jiném formátu (#2287): hotový soubor a jeho vyžádání.
        Route::get('/companies/{company}/papers/{paper}/files/{format}', [PaperFileController::class, 'show'])->whereUuid(['company', 'paper'])
            ->name('companies.papers.files.show');
        Route::put('/companies/{company}/papers/{paper}/files/{format}', [PaperFileController::class, 'order'])->whereUuid(['company', 'paper'])
            ->name('companies.papers.files.order');
        // Příběh vystaveného dokladu (#1511): vystaveno, odesláno, otevřeno, zaplaceno, dobropis.
        Route::get('/companies/{company}/documents/{document}/story', DocumentStoryController::class)->whereUuid(['company', 'document'])
            ->name('companies.documents.story');
        // Odkaz do portálu k dokladu, který řemeslník pošle zákazníkovi sám přes Sdílet (#2047).
        Route::post('/companies/{company}/portal-links', [PortalLinkController::class, 'issue'])->whereUuid('company')
            ->middleware('idempotent')->name('companies.portal-links.issue');
        // Předávací protokol (#1951): čtení pro obrazovku podpisu; podpis je níž mimo transakci.
        Route::get('/companies/{company}/handover-protocols/{protocol}', [HandoverProtocolController::class, 'show'])->whereUuid(['company', 'protocol'])
            ->name('companies.handover-protocols.show');
        // Řádek „Smazat účet“ v Účtu (#323): otevře tutéž kartu jako Bára.
        Route::post('/companies/{company}/account-deletion', AccountDeletionController::class)->whereUuid('company')
            ->middleware('idempotent')->name('companies.account-deletion');
        // Odnes si všechno (#71): spuštění exportu, jeho stav a archiv podle podepsaného odkazu.
        Route::post('/companies/{company}/exports', [ExportController::class, 'start'])->whereUuid('company')
            ->middleware('idempotent')->name('companies.exports.start');
        Route::get('/companies/{company}/exports', [ExportController::class, 'latest'])->whereUuid('company')->name('companies.exports.latest');
        Route::get('/companies/{company}/exports/{export}', [ExportController::class, 'show'])->whereUuid(['company', 'export'])->name('companies.exports.show');
        Route::get('/companies/{company}/exports/{export}/archive', [ExportController::class, 'archive'])->whereUuid(['company', 'export'])
            ->name(ExportController::ARCHIVE_ROUTE);
        // Diktát (#268): začátek; okna a konec jsou níž mimo transakci.
        Route::post('/companies/{company}/dictations', [DictationController::class, 'start'])->whereUuid('company')
            ->middleware('idempotent')->name('companies.dictations.start');
    });
});

// Dotazy do registru firem (#74) čekají na ARES mimo transakci požadavku (ActForCompanyWithoutTransaction).
Route::middleware(['throttle:'.RateLimits::BUSINESS_REGISTER, 'company.without_transaction'])->group(function () {
    Route::post('/companies/{company}/business-register/search', BusinessRegisterController::class)->whereUuid('company')
        ->name('companies.business-register.search');
    Route::put('/companies/{company}/details/from-register', [CompanyDetailsController::class, 'fromRegister'])->whereUuid('company')
        ->middleware('idempotent')->name('companies.details.from-register');
});

// Okna a konec diktátu (#268) čekají na model mimo transakci požadavku; posílá je gateway hlasu (#108).
Route::middleware('company.without_transaction')->group(function () {
    // Soubor do rozhovoru (#504): ukládá se mimo transakci, kontrola virů běží po něm.
    Route::put('/companies/{company}/conversation/files/{entry}', [ConversationController::class, 'file'])->whereUuid(['company', 'entry'])
        ->name('companies.conversation.files.put');
    // Podpis předávacího protokolu (#1951): obrázek podpisu se ukládá mimo transakci, pak podpis akcí.
    Route::post('/companies/{company}/handover-protocols/{protocol}/signature', [HandoverProtocolController::class, 'sign'])->whereUuid(['company', 'protocol'])
        ->middleware('idempotent')->name('companies.handover-protocols.signature');
    Route::post('/companies/{company}/dictations/{dictation}/windows', [DictationController::class, 'window'])->whereUuid(['company', 'dictation'])
        ->name('companies.dictations.windows');
    Route::post('/companies/{company}/dictations/{dictation}/finish', [DictationController::class, 'finish'])->whereUuid(['company', 'dictation'])
        ->name('companies.dictations.finish');
    // Odpověď na otázku po domluvení (#1149): po poslední odpovědi vznikne návrh z hotového bloku.
    Route::post('/companies/{company}/dictations/{dictation}/answers', [DictationController::class, 'answer'])->whereUuid(['company', 'dictation'])
        ->middleware('idempotent')->name('companies.dictations.answers');
});

// Webhooky Vonage (#1033): veřejná adresa s limitem podle adresy, pak každý projde jen s platným
// podpisem Vonage, jinak 401 bez zápisu. Každé odmítnutí je `warning` v logu.
Route::prefix('webhooks/vonage')->middleware(['throttle:'.RateLimits::VONAGE_WEBHOOK, 'vonage.signed'])->group(function () {
    // Příchozí SMS (#241). Bez idempotenčního klíče z telefonu: opakování zastaví unikát
    // (`provider`, `provider_message_id`) v `Inbox` (výjimka v `tests/Arch/IdempotentWritesTest.php`).
    Route::post('/messages/inbound', VonageInboundMessageController::class)->name('webhooks.vonage.messages.inbound');
    // Doručenky (#1034): idempotentní a monotónní (starší stav nepřepíše novější), viz `DeliveryReceipts`.
    Route::post('/messages/status', VonageMessageStatusController::class)->name('webhooks.vonage.messages.status');
});

// Události e-mailu z Amazon SES přes SNS (#1594): veřejná adresa s limitem podle adresy, pak projde jen podepsaná
// zpráva tématu událostí SES, jinak 401 bez zápisu (`VerifySnsSignature`). Opakování zastaví idempotenční klíče
// `DeliveryReceipts` a stížnosti, starší stav nepřepíše novější.
Route::post('/webhooks/ses/events', SesEventController::class)
    ->middleware(['throttle:'.RateLimits::SES_WEBHOOK, VerifySnsSignature::class])->name('webhooks.ses.events');

// Příchozí e-mail na adresu parťáka (#242): veřejná adresa, pak projde jen webhook ověřený nastaveným poskytovatelem, jinak
// 401 bez zápisu. Limit podle adresy sdílí s událostmi SES: v provozu volá oba webhooky SNS. Opakování zastaví unikát
// (`provider`, `provider_message_id`) v `Inbox` (výjimka v `tests/Arch/IdempotentWritesTest.php`).
Route::post('/webhooks/email/inbound', InboundEmailController::class)
    ->middleware(['throttle:'.RateLimits::SES_WEBHOOK, VerifyInboundEmail::class])->name('webhooks.email.inbound');
// Platby předplatného (#319): veřejná adresa s limitem podle adresy; poskytovatele vybírá jméno v adrese a projde
// jen webhook s jeho platným podpisem, jinak 401 bez zápisu (`VerifyPaymentSignature`). Opakované doručení zastaví idempotenční klíč
// z poskytovatele a ID platby. S vypnutými platbami adresa neexistuje.
Route::post('/webhooks/subscription-payments/{gateway}', SubscriptionPaymentController::class)
    ->middleware(['throttle:'.RateLimits::PAYMENT_WEBHOOK, VerifyPaymentSignature::class])->name('webhooks.subscription_payments');
