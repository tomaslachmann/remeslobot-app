<?php

use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\ForgettableRecordInput;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\PersonalInput;
use App\Domain\Contacts\Actions\ForgetHeldMessages;
use App\Domain\Contacts\Actions\HoldContactMessage;
use App\Domain\Contacts\Actions\ResolveContactConflict;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Actions\AttachEntryThinking;
use App\Domain\Conversation\Actions\KeepChangeSentence;
use App\Domain\Conversation\Actions\KeepConversationSummary;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Drawer\Searches\Actions\AdvanceDrawerSearch;
use App\Domain\Drawer\Searches\Actions\StartDrawerSearch;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\EditHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\RenameJob;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Actions\RemovePersonIdentifier;
use App\Domain\People\Actions\ResolveSender;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Actions\SetSignedPersonBillingDetails;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\Actions\AnswerInConversation;
use App\Domain\Proposals\Actions\AnswerProposal;
use App\Domain\Proposals\Actions\AnswerSignedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\ReplaceEditedCard;
use App\Domain\Proposals\Actions\RequestSignature;
use App\Domain\Proposals\Actions\SupersedeProposal;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Rooms\EmailThreads\RecordInboundEmail;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\AgreeRules;
use App\Domain\Rules\Actions\AgreeSignedRule;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use Tests\Support\Arch\ActionTypes;

/*
 * Vstup záznamu příkazu je auditní stopa a vyprázdnit jde jen u akcí, které nesou text ke
 * skutečnému zapomenutí (#284). Seznam je schválený: každý další nositel je vidět v diffu
 * a v review, stejně jako modul, který vyprázdnění volá.
 */
test('vstup příkazu jde vyprázdnit jen u schváleného seznamu akcí', function () {
    $approved = [
        RememberMemory::class, SyncContacts::class, SetContactPrivacy::class, ResolveContactConflict::class, HoldContactMessage::class, ForgetHeldMessages::class,
        // Texty bez vazby na člověka, při výmazu mizí za celou firmu, a přemýšlení, které se k záznamu nezapsalo (#1570).
        KeepConversationSummary::class, KeepChangeSentence::class, StartDrawerSearch::class, AdvanceDrawerSearch::class, AttachEntryThinking::class,
    ];
    $forgettable = array_values(array_filter(ActionTypes::all(), fn (string $type) => is_a($type, ForgettableInput::class, true)));

    expect($forgettable)->toEqualCanonicalizing($approved);
});

// Užší značka: jen vstup jednoho záznamu, ostatní záznamy téhož typu zůstávají (#907).
test('vstup jednoho záznamu příkazu jde vyprázdnit jen u schváleného seznamu akcí', function () {
    $approved = [RaiseProposal::class];
    $forgettable = array_values(array_filter(ActionTypes::all(), fn (string $type) => is_a($type, ForgettableRecordInput::class, true)));

    expect($forgettable)->toEqualCanonicalizing($approved);
});

// Užší redakce při výmazu člověka (#1570): akce sama jmenuje pole s osobními údaji, ostatní pole vstupu zůstávají.
test('pole vstupu příkazu jde redigovat jen u schváleného seznamu akcí', function () {
    $approved = [
        AddJobContact::class, AdvanceJobStatus::class, CreateJob::class, KeepEnquiryBrief::class, OpenEnquiry::class, OverrideJobStatus::class, RenameJob::class, SetJobSite::class,
        AddPersonIdentifier::class, CreatePerson::class, NamePerson::class, RecordPersonNameForms::class, RecordUnverifiedContact::class, RemovePersonIdentifier::class,
        ResolveSender::class, SetPersonBillingDetails::class, SetSignedPersonBillingDetails::class, CreatePaper::class, EditPaper::class,
        AddNotebookEntry::class, AgreeRule::class, AgreeRules::class, AgreeSignedRule::class, CorrectCost::class, DeclineQuote::class, IssueCreditNote::class, RecordCost::class, RecordInboundEmail::class,
        AppendEntry::class, AttachEntryThinking::class,
        IssueDocument::class, ReviseInvoiceDraft::class, DraftHandoverProtocol::class, EditHandoverProtocol::class, SignHandoverProtocol::class,
        // Karty: slova řemeslníka v odpovědi, obsah nástupce a důvod stažení; `RaiseProposal` jen odmítnuté pokusy.
        AnswerCardBySentence::class, AnswerInConversation::class, AnswerProposal::class, AnswerSignedProposal::class, RaiseProposal::class,
        ReplaceEditedCard::class, RequestSignature::class, SupersedeProposal::class, WithdrawProposal::class,
    ];
    $personal = array_values(array_filter(ActionTypes::all(), fn (string $type) => is_a($type, PersonalInput::class, true)));

    expect($personal)->toEqualCanonicalizing($approved);
    foreach ($personal as $type) {
        // Pole musí být veřejná vlastnost akce, jinak by redakce do vstupu přidala nový klíč a nic nesmazala.
        expect(array_diff($type::personalInput(), array_keys(get_class_vars($type))))->toBe([], $type);
    }
});

arch('vstup příkazu vyprazdňuje jen záznam příkazů, paměť, kontakty a kroky výmazu člověka')
    ->expect(InvocationInput::class)
    ->toOnlyBeUsedIn(['App\Domain\Actions\Actions', 'App\Domain\Actions\Internal', 'App\Domain\Assistant\PersonErasure', 'App\Domain\Conversation\Kinds\Erased', 'App\Domain\Memories', 'App\Domain\Contacts', 'App\Domain\Jobs', 'App\Domain\People', 'App\Domain\Costs\PersonErasure', 'App\Domain\Documents\PersonErasure', 'App\Domain\HandoverProtocols\PersonErasure', 'App\Domain\Notebook\PersonErasure', 'App\Domain\Papers\PersonErasure', 'App\Domain\Proposals\PersonErasure', 'App\Domain\Quotes\PersonErasure', 'App\Domain\Rooms\PersonErasure', 'App\Domain\Rules\PersonErasure', 'Tests']);

/**
 * Textová pole vstupů, která po výmazu člověka smí zůstat: o zákazníkovi nic neříkají. Pole, které může nést jméno,
 * kontakt, adresu nebo volný text o člověku, sem nepatří, má ho jmenovat {@see PersonalInput::personalInput()}.
 */
const TEXT_WITHOUT_PERSON = [
    'kód, druh, kanál nebo stav ze seznamu' => [
        'AccessGrants\DeclineAccess' => ['kind'], 'AccessGrants\GrantAccess' => ['kind'], 'AccessGrants\OfferAccess' => ['kind'], 'AccessGrants\RevokeAccess' => ['kind'],
        'Appointments\ProposeAppointmentTime' => ['chosenBy'], 'Appointments\RunAppointmentTimer' => ['timer'],
        'Assistant\Modes\Watcher\Cues\RecordCue' => ['subjectType'], 'Assistant\Modes\Watcher\Cues\TakeCues' => ['subjectType'],
        'Assistant\Modes\Watcher\Decisions\RecordDecision' => ['subjectType'],
        'Conversation\AppendEntry' => ['kind'], 'CustomerPortal\Messages\RecordUnsentMessage' => ['code'],
        'Costs\AttachCostReceipt' => ['receiptCurrency', 'expectedCurrency'], 'Costs\ClarifyCost' => ['currency'], 'Costs\RecordCost' => ['currency', 'unclear'],
        'Dictation\AnswerQuestion' => ['slot'], 'Documents\CreateDocumentDraft' => ['docType'],
        'Exports\StartExport' => ['kind'],
        'Files\Internal\ReserveFile' => ['mime', 'subjectType', 'retentionClass'],
        'Jobs\CreateJob' => ['sourceChannel'], 'Jobs\OpenEnquiry' => ['sourceChannel'],
        'Notebook\AddNotebookEntry' => ['origin', 'repeat'], 'Notebook\ChangeNotebookEntryState' => ['state'],
        'Papers\CreatePaper' => ['signers'], 'Papers\EditPaper' => ['signers'],
        'Proposals\RaiseProposal' => ['type', 'subjectType', 'ruleSubjectType'],
        'People\AddPersonIdentifier' => ['type'], 'People\CreatePerson' => ['roles'], 'People\RemovePersonIdentifier' => ['type'],
        'People\ResolveSender' => ['type'], 'People\SetPreferredChannel' => ['channel'],
        // Kódy důvodů nepřijatých příloh a jejich počty.
        'Rooms\EmailThreads\RecordInboundEmail' => ['outcome'],
        'Rooms\ReceiveMessage' => ['channel', 'provider'], 'Rooms\RecordDemoRoom' => ['channel'],
        'Rooms\Outbound\QueueMessage' => ['channel', 'sendWindow', 'template', 'topic', 'linkKind'], 'Rooms\Outbound\RecordDispatch' => ['provider', 'reason'],
        // Důvod skládá kód ze stálých vět a názvu kanálu.
        'Rooms\Outbound\RefuseOutbound' => ['code', 'reason'],
        'Rooms\Outbound\TemplateWordings\SetTemplateWording' => ['template'],
        'Rules\AgreeRule' => ['kind', 'scopeType', 'origin'], 'Steps\RecordStep' => ['deferredCommand'],
        'Scheduling\PlanActivity' => ['activity'],
        'Subscriptions\RecordFailedPayment' => ['gateway'], 'Subscriptions\RecordPeriodPayment' => ['gateway', 'billingPeriod', 'currency'],
    ],
    'otisk, klíč, odkaz na záznam nebo verze programu' => [
        'Assistant\Modes\Watcher\Cues\RecordCue' => ['sourceRef'],
        'CustomerPortal\Internal\IssuePortalLink' => ['tokenHash'], 'Documents\IssueDocument' => ['previewDigest'],
        'Documents\RecordDocumentRender' => ['sha256', 'templateVersion', 'rendererVersion'], 'Documents\RecordDocumentRenderFailure' => ['exception'],
        // ID záznamů v archivu a kódy, co z nich chybí.
        'Exports\FinishExport' => ['items'],
        'Files\Internal\RecordScan' => ['signature'], 'Files\Internal\ReserveFile' => ['sha256'],
        'HandoverProtocols\EditHandoverProtocol' => ['photoFileIds'],
        // ID člověka a otisk schválené karty; obojí drží i sám návrh.
        'People\EraseSignedPerson' => ['erasure', 'approvedMessage'],
        'HandoverProtocols\RecordHandoverRender' => ['sha256', 'templateVersion', 'rendererVersion'], 'HandoverProtocols\RecordHandoverRenderFailure' => ['exception'],
        'Notebook\AddNotebookEntry' => ['personIds'],
        'Papers\RecordPaperRender' => ['sha256', 'templateVersion', 'rendererVersion', 'format'], 'Papers\RecordPaperRenderFailure' => ['exception', 'format'],
        'People\RecordIdentifierComplaint' => ['fingerprint'], 'PriceList\RecordPricePhoto' => ['sha256'],
        'Proposals\RaiseProposal' => ['idempotencyKey', 'agentVersion'],
        'Quotes\RecordQuoteRender' => ['sha256', 'templateVersion', 'rendererVersion'], 'Quotes\RecordQuoteRenderFailure' => ['exception'],
        // ID termínu s novým začátkem, u přeskočeného stálá věta z kódu; jména zákazníků v nich nejsou (#1611).
        'Proposals\RecordAppointmentMoves' => ['moved', 'skipped'],
        'Rooms\Outbound\QueueMessage' => ['idempotencyKey', 'approvedBy', 'linkRef', 'resendOf'], 'Rooms\Outbound\RefuseOutbound' => ['replyTo'],
        // Pořadí vybraných částí karty, odpovědi na střety (pořadí a ID verzí) a otisk dohod, nad kterými vznikla.
        'Rules\AgreeRule' => ['originRef', 'supersedes', 'ends', 'settles'], 'Rules\AgreeRules' => ['chosen', 'decisions', 'basis'],
    ],
    'pořadí, množství a částka opravené položky' => ['Documents\IssueCreditNote' => ['corrections']],
    // Zpráva schválené karty (`ProposalSignature`): ID firmy a návrhu, otisk obsahu a rozhodnutí. Slova řemeslníka v ní být
    // nemohou: karta dokladu chce podpis nebo podepsanou dohodu a větou schválit nejde. U karty s podpisem drží totéž i návrh
    // po výmazu; u faktury vystavené dohodou tu zůstává původní otisk karty, ze kterého se jméno přečíst nedá (ADR 0040).
    'ID, otisk a rozhodnutí schválené karty' => ['Documents\IssueCreditNote' => ['approvedMessage'], 'Documents\IssueDocument' => ['approvedMessage']],
    'datum nebo čas' => [
        'Appointments\HoldAppointment' => ['during'], 'Appointments\ProposeAppointmentTime' => ['during'], 'Appointments\RecordAgreedAppointment' => ['during'],
        'Appointments\RecordAgreedReschedule' => ['during'], 'Appointments\RescheduleForCustomer' => ['during'],
        'Assistant\Modes\Watcher\Cues\RecordCue' => ['dueAt', 'localDate'], 'Assistant\Modes\Watcher\Decisions\RecordDecision' => ['localDate', 'revisitAt'],
        'Calendar\SetCalendarSettings' => ['workingHours'], 'Calendar\SetMemberWorkingHours' => ['workingHours'], 'Conversation\ReserveChangeSentence' => ['attemptedOn'],
        'Costs\ClarifyCost' => ['purchasedOn'], 'Costs\CorrectCost' => ['purchasedOn'], 'Costs\RecordCost' => ['purchasedOn'],
        'Demo\Calendar\RecordDemoCalendar' => ['busyFrom', 'busyTo', 'absenceFirstDay', 'absenceReturnDate'],
        'Documents\RecordManualPayment' => ['toldAt'], 'Rooms\Outbound\RequeueJudgedMessage' => ['seenAt'],
        'Rooms\Outbound\Settings\SetInitiationWindow' => ['week'],
        'Scheduling\PlanActivity' => ['scheduledFor', 'runAt'],
        'Subscriptions\RecordFailedPayment' => ['failedAt'], 'Subscriptions\RecordPeriodPayment' => ['paidAt'],
    ],
    'údaj firmy, jejího člena, dodavatele nebo ceníku, ne zákazníka' => [
        'Company\AddBankAccount' => ['accountNumber', 'approvedMessage'], 'Company\AddMember' => ['role'], 'Company\ChooseAssistantPair' => ['pair'],
        'Company\ConfirmCompanyDetails' => ['details'], 'Company\ConfirmSignedCompanyDetails' => ['details', 'approvedMessage'],
        'Company\CreateCompany' => ['slug', 'name', 'phoneRegion'], 'Company\RemoveBankAccount' => ['approvedMessage'], 'Company\RenameCompany' => ['name'],
        'Company\SetDefaultBankAccount' => ['approvedMessage'], 'Company\SetHomeBase' => ['homeBase'], 'Company\SetPhoneRegion' => ['region'],
        'Company\SetPriceBasis' => ['priceBasis', 'approvedMessage'], 'Company\SetTradeAndRegion' => ['trade', 'region'],
        'Company\SetTradesmanSalutation' => ['salutation'], 'Company\SwitchReducedMode' => ['reason', 'reasonSince', 'month', 'to'],
        'Costs\ClarifyCost' => ['supplier'], 'Costs\RecordCost' => ['supplier'], 'Costs\RecordReceiptLines' => ['lines'],
        'PriceList\AddPriceListItem' => ['name', 'unit', 'vatCode'], 'PriceList\ChangePriceListItemPrice' => ['approvedMessage'],
        'PriceList\ConfirmPriceListItem' => ['vatCode', 'approvedMessage'], 'PriceList\ConfirmPriceListItems' => ['items', 'approvedMessage'],
        'PriceList\CorrectPriceListItem' => ['name', 'unit', 'vatCode'], 'PriceList\EditConfirmedPriceListItem' => ['name', 'unit', 'vatCode', 'approvedMessage'],
        // Znění šablony pro všechny zákazníky firmy (#56): hodnoty o zákazníkovi dosazuje kód až při odeslání, ve znění nejsou.
        'PriceList\RetirePriceListItem' => ['approvedMessage'], 'Rooms\Outbound\TemplateWordings\SetTemplateWording' => ['text'], 'Rules\AdoptRuleTemplates' => ['trade'], 'Subscriptions\SetOverageCap' => ['approvedMessage'],
        'Subscriptions\ChooseBillingPeriod' => ['billingPeriod'], 'Subscriptions\StartSubscription' => ['plan', 'billingPeriod'],
        // Opis položek z fotky do ceníku: název, u kterého model nepotvrdí, že je obecný, čtení zahodí dřív, než ho uloží
        // (`PricePhotoReader`). Stojí to na úsudku modelu, ne na kontrole v kódu: údaj, který model přehlédne, tu zůstane.
        'PriceList\RecordPricePhoto' => ['reading'],
        // Smyšlený zákazník ukázky.
        'Rooms\RecordDemoRoom' => ['body'],
    ],
];

/**
 * TODO(#1570): pole, která osobní údaj zákazníka nést mohou a výmaz je zatím nerediguje. Seznam se jen zkracuje: nová
 * akce sem nepatří, dostane rovnou {@see PersonalInput} a krok výmazu své domény.
 */
const TEXT_TO_REDACT = [
    // TODO(#1570): diktát zakladatel 27. 12. 2026 odložil jako tvrdou podmínku („Odložit, tvrdá podmínka“). Podle ID člověka v diktátu se dřívější stavy ve vstupech nenajdou.
    'Dictation\AnswerQuestion' => ['slots', 'correction', 'value'], 'Dictation\AppendSegments' => ['segments'],
    'Dictation\FinishDictation' => ['block', 'corrections', 'questions', 'remainder'], 'Dictation\RecordWindow' => ['block', 'corrections', 'remainder'],
    'Quotes\CreateQuote' => ['content'], 'Quotes\EditQuote' => ['content'], 'Quotes\SendQuote' => ['approvedMessage'],
    'Rooms\ReceiveMessage' => ['body', 'conversationKey', 'quarantine'], 'Rooms\SettleQuarantine' => ['quarantine', 'expected'],
    'Rooms\Outbound\QueueMessage' => ['body', 'claims'], 'Rooms\Outbound\RecordSubject' => ['subject'],
    'Steps\RecordStep' => ['result'], 'Steps\UpdateStepResult' => ['changes'],
];

/** Může vlastnost akce nést text? Číslo, výčet, datum a jedno ID (jméno končí na `Id`) ne, cokoli jiného ano: seznam `…Ids` je pole a může nést i `offeredPlaceIds`. */
function carriesText(ReflectionProperty $property): bool
{
    if (preg_match('/Id$/', $property->getName()) === 1) {
        return false;
    }
    $type = $property->getType();
    if (! $type instanceof ReflectionNamedType) {
        return true;
    }

    return ! in_array($type->getName(), ['int', 'float', 'bool', LocalDate::class, TimeRange::class], true)
        && ! is_a($type->getName(), UnitEnum::class, true) && ! is_a($type->getName(), DateTimeInterface::class, true);
}

/**
 * Nová akce nebo nové textové pole tenhle test shodí, dokud se nerozhodne, jestli nese osobní údaj (#1570, review
 * #2266: `OpenEnquiry` chyběla, protože seznam nositelů hlídá jen akce, které značku už mají). Akce uživatele mění jen
 * jeho vlastní účet, výmaz zákazníka se jich netýká; {@see ForgettableInput} se vyprazdňuje celá.
 * Hlídá jen vstupy. Výsledek s osobním údajem jmenuje krok výmazu své domény (`PeopleErasureStep`), schéma ho nepozná.
 */
test('každé textové pole vstupu akce se při výmazu rediguje, nebo je zapsané, proč ne', function () {
    $unmarked = [];
    foreach (ActionTypes::company() as $type) {
        if (is_a($type, ForgettableInput::class, true)) {
            continue;
        }
        $marked = is_a($type, PersonalInput::class, true) ? $type::personalInput() : [];
        foreach ((new ReflectionClass($type))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (carriesText($property) && ! in_array($property->getName(), $marked, true)) {
                $unmarked[] = str_replace(['App\Domain\\', 'Actions\\'], '', $type).'.'.$property->getName();
            }
        }
    }
    $listed = [];
    foreach ([...array_values(TEXT_WITHOUT_PERSON), TEXT_TO_REDACT] as $actions) {
        foreach ($actions as $action => $fields) {
            $listed = [...$listed, ...array_map(fn (string $field) => "{$action}.{$field}", $fields)];
        }
    }

    expect(array_values(array_diff($unmarked, $listed)))->toBe([], 'Textové pole bez rozhodnutí: označ ho v personalInput(), nebo zapiš, proč osobní údaj nenese.')
        ->and(array_values(array_diff($listed, $unmarked)))->toBe([], 'Zastaralé řádky seznamu.')
        ->and($listed)->toBe(array_values(array_unique($listed)));
});
