<?php

use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Actions\Actor;
use App\Domain\Actions\HardLimit;
use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Actions\Risk\RiskClasses;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Calendar\AppointmentKind;
use Tests\Support\Arch\ActionTypes;
use Tests\Support\Risk\ApprovedRiskTable;
use Tests\Support\Risk\GrantedAreas;

/*
 * Zařazení typů akcí do tříd rizika (#212), zapsané nezávisle na značkách: každé přeřazení je
 * vidět v diffu a v review. Kontakty a zakázky jsou za uživatele volné, nastavení firmy
 * a kalendáře na povolení, slevy a vlastní pravidla parťáka vždy na potvrzení (zakladatel
 * 3. 11. 2026). Peníze (doklad, storno, potvrzení platby) budou na povolení jako ostatní oblasti.
 */

/**
 * Schválené zařazení: typ akce → třídy rizika.
 *
 * @return array<class-string, list<string>>
 */
function approvedActionClasses(): array
{
    $untilGranted = ['confirm_until_granted'];
    $settings = ['confirm_until_granted', 'customer_never'];
    $people = ['customer_never', 'free_for_user'];
    $always = ['always_confirm'];
    $free = ['free'];
    $bankAccounts = ['always_confirm', 'confirm_until_granted', 'customer_never'];

    return [
        // Přístupy (#77): „Teď ne“ přístup nemění, parťák ho za uživatele smí sám; zákazník nikdy.
        'App\Domain\AccessGrants\Actions\DeclineAccess' => $people,
        // Udělení přístupu je změna přístupů parťáka: vždy na potvrzení (CONTEXT: Třída rizika; review PR #2097).
        'App\Domain\AccessGrants\Actions\GrantAccess' => ['always_confirm', 'customer_never'],
        // Nabídka přístupu je jen otázka řemeslníkovi bez dopadu ven; porada ji dělá sama za sebe (#77).
        'App\Domain\AccessGrants\Actions\OfferAccess' => $free,
        // Vypnutí přístupu Bára provede hned na výslovný pokyn řemeslníka (#1634, zakladatel 20. 12. 2026: „Bára sama (Doporučeno)“).
        'App\Domain\AccessGrants\Actions\RevokeAccess' => $people,
        // Zákazník přijme čas, který řemeslník sám schválil (#1083, zakladatel 15. 11. 2026: „Odpovědí v rozhovoru (Recommended)“).
        'App\Domain\Appointments\Actions\AcceptOfferedTime' => ['request_until_granted'],
        'App\Domain\Appointments\Actions\CancelAppointment' => $untilGranted,
        // Zákazník v rozhovoru zruší svůj domluvený termín (#1605, zakladatel 25. 11. 2026: „Vyřídí sama (Doporučeno)“; třídu rizika zvolila implementace jako u WithdrawHeldTime).
        'App\Domain\Appointments\Actions\CancelForCustomer' => ['request_until_granted'],
        // Řemeslník ruší termín a zákazník dostane zprávu kartou (#1602, zakladatel 25. 11. 2026: „Karta bez Face ID (Doporučeno)“): jako zrušení a uvolnění.
        'App\Domain\Appointments\Actions\CancelForTradesman' => $untilGranted,
        // Termín zapsaný omylem, o kterém zákazník neví, zruší Bára na výslovný pokyn bez karty (#1602, zakladatel 25. 11. 2026: „Sama na výslovný pokyn (Doporučeno)“).
        'App\Domain\Appointments\Actions\CancelMistakenAppointment' => $people,
        'App\Domain\Appointments\Actions\ConfirmAppointment' => $untilGranted,
        'App\Domain\Appointments\Actions\DeclineAppointment' => $untilGranted,
        'App\Domain\Appointments\Actions\ExtendAppointmentHold' => $untilGranted,
        'App\Domain\Appointments\Actions\HoldAppointment' => ['request_until_granted'],
        // „Nech mi volno“ v detailu volného okna (#610): vlastní čas řemeslníka jako `RecordBusyTime`, nic ven.
        'App\Domain\Appointments\Actions\LeaveWindowFree' => $people,
        'App\Domain\Appointments\Actions\ProposeAppointmentTime' => $untilGranted,
        // Termín domluvený mimo aplikaci zapíše řemeslník nebo Bára na jeho výslovný pokyn, bez karty (#1598, zakladatel 25. 11. 2026: „Sama na výslovný pokyn (Doporučeno)“).
        'App\Domain\Appointments\Actions\RecordAgreedAppointment' => $people,
        // Přesun domluvený mimo aplikaci zapíše řemeslník nebo Bára na jeho výslovný pokyn bez karty, cestou #1598 (#1913, zakladatel 25. 11. 2026: „Sama na výslovný pokyn (Doporučeno)“).
        'App\Domain\Appointments\Actions\RecordAgreedReschedule' => $people,
        'App\Domain\Appointments\Actions\ReleaseAppointment' => $untilGranted,
        'App\Domain\Appointments\Actions\ReleaseLostHold' => $untilGranted,
        'App\Domain\Appointments\Actions\ReleaseOrphanedReschedule' => $untilGranted,
        'App\Domain\Appointments\Actions\ReleaseReturnedHold' => $untilGranted,
        // Zákazník v rozhovoru požádá o přesun domluveného termínu, nový čas čeká na řemeslníka (#1605, zakladatel 25. 11. 2026: „Vyřídí sama (Doporučeno)“; třídu rizika zvolila implementace jako u WithdrawHeldTime).
        'App\Domain\Appointments\Actions\RescheduleForCustomer' => ['request_until_granted'],
        'App\Domain\Appointments\Actions\RunAppointmentTimer' => $untilGranted,
        // Zákazník v rozhovoru odvolá vlastní čekající žádost (#1210, zakladatel 18. 11. 2026: „Bára uvolní a řekne to (Recommended)“).
        'App\Domain\Appointments\Actions\WithdrawHeldTime' => ['request_until_granted'],
        // Karta nad denním stropem (#248): jen podnět sloučený do večerní porady, bez dopadu ven.
        'App\Domain\Assistant\Modes\Watcher\Cards\Actions\DeferCardToBriefing' => $free,
        // Podnět (#222): jen zápis důvodu k zamyšlení, bez dopadu ven.
        'App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue' => $free,
        'App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues' => $free,
        'App\Domain\Assistant\Modes\Watcher\Cues\Actions\WakeCue' => $free,
        'App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision' => $free,
        // Obsazeno z věty (#313): vlastní čas řemeslníka bez dopadu ven; zákazník obsazení nezapisuje.
        // Zrušení obsazení a nepřítomnosti z věty (#1478): vlastní čas řemeslníka, nic ven.
        'App\Domain\Calendar\Actions\CancelCalendarEntry' => $people,
        'App\Domain\Calendar\Actions\RecordAbsence' => $people,
        'App\Domain\Calendar\Actions\RecordBusyTime' => $people,
        'App\Domain\Calendar\Actions\SetCalendarSettings' => $settings,
        'App\Domain\Calendar\Actions\SetMemberWorkingHours' => $settings,
        'App\Domain\Company\Actions\AcceptMembership' => $always,
        // Bankovní účet firmy (#271), zakladatel 22. 11. 2026: „Vždy potvrdit + podpis“. Podpis zařízení dává třídu
        // `confirm_until_granted`, přísnější `always_confirm` ji přebije i s povolením oblasti.
        'App\Domain\Company\Actions\AddBankAccount' => $bankAccounts,
        'App\Domain\Company\Actions\AddMember' => $always,
        // Výběr dvojice jméno a hlas (#1649): přímá volba řemeslníkovým ťuknutím, bez karty; zákazník nikdy.
        'App\Domain\Company\Actions\ChooseAssistantPair' => $people,
        'App\Domain\Company\Actions\ConfirmCompanyDetails' => $settings,
        // Údaje firmy se změnou IČO nebo plátcovství DPH (#1498), zakladatel 25. 11. 2026: „Podpis jen DPH a IČO
        // (Doporučeno)“. Nastavení jako `ConfirmCompanyDetails`; podpis zařízení povolení oblasti nenahradí.
        'App\Domain\Company\Actions\ConfirmSignedCompanyDetails' => $settings,
        'App\Domain\Company\Actions\CreateCompany' => $always,
        // Zaplacená firma po konci zkušebního období (#2496): mezi platící ji převádí jen systém.
        'App\Domain\Company\Actions\EndPaidTrial' => ['always_confirm', 'customer_never'],
        // Odebrání účtu (#82): účet je, kam zákazníci platí, proto stejně jako přidání a výchozí (orchestrátor 8. 12. 2026).
        'App\Domain\Company\Actions\RemoveBankAccount' => $bankAccounts,
        'App\Domain\Company\Actions\RenameCompany' => $settings,
        'App\Domain\Company\Actions\SetDefaultBankAccount' => $bankAccounts,
        // Výchozí místo člena (#819): nastavení jako pracovní doba člena, zákazník ho nezmění nikdy.
        'App\Domain\Company\Actions\SetHomeBase' => $settings,
        'App\Domain\Company\Actions\SetPhoneRegion' => $settings,
        // Základ cen v ceníku (#526, zakladatel 25. 11. 2026): změna kartou s Face ID, jako změna ceny položky.
        'App\Domain\Company\Actions\SetPriceBasis' => $settings,
        'App\Domain\Company\Actions\SetTradeAndRegion' => $settings,
        // Oslovení člena (#1646): nastavení jako výchozí místo člena, zákazník ho nezmění nikdy.
        'App\Domain\Company\Actions\SetTradesmanAddress' => $settings,
        // Oslovení v rozhovoru (#1651): nastavení jako oslovení tykání/vykání, zákazník ho nezmění nikdy.
        'App\Domain\Company\Actions\SetTradesmanSalutation' => $settings,
        // Přepínač úsporného režimu (#1118): přepíná systém, parťák ho jen navrhne, zákazník nikdy.
        'App\Domain\Company\Actions\SwitchReducedMode' => $always,
        // Konec zkušebního období (#316): do úsporného režimu převádí jen systém.
        'App\Domain\Company\ReducedMode\Reasons\TrialEnd\EndTrial' => ['always_confirm', 'customer_never'],
        // Kontakty (#236): osobní data člena, bez dopadu ven; zákazník nikdy.
        'App\Domain\Contacts\Actions\ErasePersonContacts' => $people,
        // Zpráva zadržená z čísla v kontaktech člena (#238): čeká na jeho odpověď a po ní zmizí.
        'App\Domain\Contacts\Actions\ForgetHeldMessages' => $people,
        'App\Domain\Contacts\Actions\HoldContactMessage' => $people,
        // Označení otázky tahem, ve kterém zazněla (#1571): jako odpověď na ni.
        'App\Domain\Contacts\Actions\RaiseContactQuestions' => $people,
        'App\Domain\Contacts\Actions\ResolveContactConflict' => $people,
        'App\Domain\Contacts\Actions\SetContactPrivacy' => $people,
        'App\Domain\Contacts\Actions\SyncContacts' => $people,
        // Záznam rozhovoru (#218): volný, ale zákazník do rozhovoru řemeslníka nepíše nikdy (#212).
        'App\Domain\Conversation\Actions\AppendEntry' => ['customer_never', 'free'],
        // Přemýšlení k bloku (#760): stejně jako záznam, strana zákazníka do rozhovoru nesahá.
        'App\Domain\Conversation\Actions\AttachEntryThinking' => ['customer_never', 'free'],
        // Věta o změnách z tahu (#461): pokus rezervuje a větu ukládá systém, strana zákazníka do rozhovoru nesahá.
        'App\Domain\Conversation\Actions\KeepChangeSentence' => ['customer_never', 'free'],
        'App\Domain\Conversation\Actions\KeepConversationSummary' => ['customer_never', 'free'],
        // Minule v rozhovoru (#220): stejně jako záznam, strana zákazníka do rozhovoru nesahá.
        'App\Domain\Conversation\Actions\MarkSeen' => ['customer_never', 'free'],
        // Rezervace pokusu o větu o změnách (#461): jako její uložení.
        'App\Domain\Conversation\Actions\ReserveChangeSentence' => ['customer_never', 'free'],
        // Doložení nákladu z věty (#1461) používá stejnou hranici jako jeho zápis.
        'App\Domain\Costs\Actions\AttachCostReceipt' => $people,
        // Zrušení chybně zapsaného nákladu (#1544, zakladatel 25. 11. 2026: „Sama na výslovný pokyn“): stav, ne smazání, hranice zápisu.
        'App\Domain\Costs\Actions\CancelCost' => $people,
        // Upřesnění nákladu (#504 B2): stejně jako zápis, doplní jen nejasné údaje.
        'App\Domain\Costs\Actions\ClarifyCost' => $people,
        // Oprava jistých údajů nákladu (#1545, #1462, zakladatel 25. 11. 2026: „Sama na výslovný pokyn“): vnitřní evidence, hranice zápisu.
        'App\Domain\Costs\Actions\CorrectCost' => $people,
        // Výslovná oprava částky z doložené účtenky (#1461) zachovává rozsah zápisu nákladů.
        'App\Domain\Costs\Actions\CorrectCostFromReceipt' => $people,
        // Odpojení omylem doložené fotky (#1461) vrací náklad do stavu po zápisu, se stejnou hranicí.
        'App\Domain\Costs\Actions\DetachCostReceipt' => $people,
        // Náklad (#504, rozhodnutí zakladatele 23. 11. 2026 v #505): interní zápis bez dopadu ven, jen za vlastníka;
        // co je nejasné, Bára se doptá. Zákazník náklady nezapisuje.
        'App\Domain\Costs\Actions\RecordCost' => $people,
        // Položky účtenky pod nákladem (#1463): podklad pro přeúčtování, náklad nemění, stejná hranice jako zápis.
        'App\Domain\Costs\Actions\RecordReceiptLines' => $people,
        // Obnovení zrušeného nákladu (#1544): vrací zrušení, stejná třída jako zrušení (jeden nástroj `cancel_cost`).
        'App\Domain\Costs\Actions\RestoreCost' => $people,
        // Odkaz do portálu (#34): dává přístup k zakázce, parťák ho bez povolení jen navrhne a zákazník ho
        // nevydá ani neodvolá (ani přes text zprávy); zařazení schválil zakladatel 22. 11. 2026 (komentář v #34).
        'App\Domain\CustomerPortal\Actions\RevokePortalLink' => $settings,
        'App\Domain\CustomerPortal\Internal\Actions\IssuePortalLink' => $settings,
        // Stopa neodeslané zprávy s odkazem do portálu (#277): zapisuje jen systém, nic nemění, jen důvod pro větu souhlasu.
        'App\Domain\CustomerPortal\Messages\Actions\RecordUnsentMessage' => $free,
        // Záznam „otevřel“ z portálu zapisuje jen zákazník přes odkaz; nic nemění, jen jednou zapíše událost (#278).
        'App\Domain\CustomerPortal\Openings\RecordPortalOpening' => $free,
        // Ukázkový kalendář pro demo:seed (#603): jako nastavení kalendáře; zapisuje jen systém.
        'App\Domain\Demo\Calendar\RecordDemoCalendar' => $settings,
        // Diktát (#268): krystalizace bloku je volná jako záznam rozhovoru, zákazník do ní nesahá.
        'App\Domain\Dictation\Actions\AnswerQuestion' => ['customer_never', 'free'],
        'App\Domain\Dictation\Actions\AppendSegments' => ['customer_never', 'free'],
        'App\Domain\Dictation\Actions\FinishDictation' => ['customer_never', 'free'],
        'App\Domain\Dictation\Actions\RecordWindow' => ['customer_never', 'free'],
        'App\Domain\Dictation\Actions\StartDictation' => ['customer_never', 'free'],
        // Přiřazení dokladu bez zakázky k zakázce téhož zákazníka (#1882): jen zařazení, nic ven, volné jako koncept dokladu; třídu zvolila implementace.
        'App\Domain\Documents\Actions\AssignDocumentToJob' => $people,
        // Koncept dokladu (#48 část A): bez čísla a bez dopadu ven, volný jako koncept nabídky; zákazník doklady nezakládá.
        'App\Domain\Documents\Actions\CreateDocumentDraft' => $people,
        'App\Domain\Documents\Actions\DeleteDocumentDraft' => $people,
        // Dobropis (#54): vrací peníze, vždy potvrzení a podpis zařízení, povolení oblasti podpis nenahradí (review #509).
        'App\Domain\Documents\Actions\IssueCreditNote' => ['always_confirm', 'confirm_until_granted', 'customer_never'],
        // Vystavení faktury (#48 část B): peníze, na povolení; podpis nahradí povolení oblasti (#275). Zákazník doklady nevystavuje.
        'App\Domain\Documents\Actions\IssueDocument' => $settings,
        // Záznam renderu PDF dokladu (#1452): zapisuje jen systém (job renderu) jako výsledek kontroly virů; jiného aktéra
        // akce odmítne (`system_required`).
        'App\Domain\Documents\Actions\RecordDocumentRender' => $untilGranted,
        // Selhání renderu PDF dokladu (#1452): stopa pro ruční kontrolu, zapisuje jen systém (`system_required`).
        'App\Domain\Documents\Actions\RecordDocumentRenderFailure' => $untilGranted,
        // Ruční platba (#52): peníze, na povolení bez podpisu (zakladatel 23. 11. 2026: „Ne, stačí potvrzení“); zákazník nikdy.
        'App\Domain\Documents\Actions\RecordManualPayment' => $settings,
        // Storno platby (#52 část C): zakladatel 23. 11. 2026 „samostatná akce, vždy potvrzená kartou“; zákazníka odmítne
        // už třída rizika `AlwaysConfirm` (`forbidden_for_customer`), dřív než kontrola vlastníka v akci.
        'App\Domain\Documents\Actions\ReversePayment' => $always,
        // Úprava položek konceptu faktury (#1487): koncept bez čísla a bez dopadu ven, volný jako úprava nabídky; zákazník doklady neupravuje.
        'App\Domain\Documents\Actions\ReviseInvoiceDraft' => $people,
        // Odpověď řemeslníka na otázku na platbu (#1522): souhlas je jeho odpověď na kartě, akce běží za něj.
        'App\Domain\Documents\Actions\SettleInvoiceReminder' => $untilGranted,
        // Průběh a výsledek hledání v šuplíku (#896): zápis bez dopadu ven, strana zákazníka do šuplíku nesahá.
        'App\Domain\Drawer\Searches\Actions\AdvanceDrawerSearch' => ['customer_never', 'free'],
        // Zrušení hledání křížkem v liště (#924): zastaví tah a odpověď, ven nejde nic; strana zákazníka do šuplíku nesahá.
        'App\Domain\Drawer\Searches\Actions\CancelDrawerSearch' => ['customer_never', 'free'],
        // Otázka z lišty v Šuplíku (#848): založí hledání a tah, ven nejde nic; strana zákazníka se do šuplíku neptá.
        'App\Domain\Drawer\Searches\Actions\StartDrawerSearch' => ['customer_never', 'free'],
        // Jen příprava případu evalů (#137): dřívější zprávě doplní tvrzení, která by u ní byla z tahu; v provozu ji nic nespouští.
        'App\Domain\Evals\Kinds\Turn\Fixtures\History\RecordSeedClaims' => $untilGranted,
        // Export dat firmy (#71): výsledek zapisuje jen systém (`system_required`); spuštění je volné za uživatele, nic nejde
        // ven a archiv si stáhne jen člen firmy, zákazník nikdy. Třídy zvolila implementace.
        'App\Domain\Exports\Actions\BeginExport' => $untilGranted,
        'App\Domain\Exports\Actions\FinishExport' => $untilGranted,
        // Odkaz na balík pro účetní (#1626): zakladatel 25. 11. 2026 „Pokaždé se zeptá (Doporučeno)“: bez dohody karta, dohoda to může povolit; zákazník nikdy.
        'App\Domain\Exports\Actions\SharePack' => $settings,
        'App\Domain\Exports\Actions\StartExport' => $people,
        'App\Domain\Files\Internal\Actions\AttachFile' => $untilGranted,
        'App\Domain\Files\Internal\Actions\DeferRecovery' => $untilGranted,
        'App\Domain\Files\Internal\Actions\DeleteFile' => $untilGranted,
        'App\Domain\Files\Internal\Actions\DetachFile' => $untilGranted,
        'App\Domain\Files\Internal\Actions\ExpirePending' => $untilGranted,
        'App\Domain\Files\Internal\Actions\FinishDeletion' => $untilGranted,
        'App\Domain\Files\Internal\Actions\FinishFile' => $untilGranted,
        // Výsledek převodu obrázku na JPEG (#1961): zapisuje jen systém, stejně jako výsledek kontroly virů.
        'App\Domain\Files\Internal\Actions\RecordConversion' => $untilGranted,
        'App\Domain\Files\Internal\Actions\RecordScan' => $untilGranted,
        'App\Domain\Files\Internal\Actions\ReserveFile' => $untilGranted,
        // Předávací protokol (#1944): koncept, úprava a zahození bez dopadu ven, volné pro uživatele firmy; zákazník protokol nezakládá.
        'App\Domain\HandoverProtocols\Actions\DiscardHandoverProtocol' => $people,
        'App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol' => $people,
        'App\Domain\HandoverProtocols\Actions\EditHandoverProtocol' => $people,
        // Záznam renderu PDF podepsaného protokolu a jeho selhání (#1952, vzor renderu dokladu #1452): zapisuje jen systém
        // (`system_required`).
        'App\Domain\HandoverProtocols\Actions\RecordHandoverRender' => $untilGranted,
        'App\Domain\HandoverProtocols\Actions\RecordHandoverRenderFailure' => $untilGranted,
        // Podpis (#1951): třídu zvolila implementace podle dílu 1; podepsat smí jen člen firmy v aplikaci, to hlídá akce sama (ne zákazník, ne Bára).
        'App\Domain\HandoverProtocols\Actions\SignHandoverProtocol' => $people,
        'App\Domain\Jobs\Actions\AddJobContact' => ['free_for_user'],
        'App\Domain\Jobs\Actions\AdvanceJobStatus' => $untilGranted,
        // Oprava omylu v zakázce (zadání orchestrátora 8. 12. 2026): změna zákazníka mění, komu zakázka patří, jako ruční přepsání stavu; přejmenování je zápis bez dopadu ven jako založení.
        'App\Domain\Jobs\Actions\ChangeJobCustomer' => $untilGranted,
        'App\Domain\Jobs\Actions\CreateJob' => ['free_for_user'],
        // Poptávka v rozhovoru se zákazníkem: z podržení termínu (rozhodnutí manažera G5 k #345) i z nové žádosti (#445).
        'App\Domain\Jobs\Actions\KeepEnquiryBrief' => $free,
        'App\Domain\Jobs\Actions\OpenEnquiry' => $free,
        // Stav zakázky z věty řemeslníka podle rozhodnutí zakladatele 25. 11. 2026 v #1574: rovnou, s krokem v deníku, který jde vrátit, bez karty; zákazník stav nemění.
        'App\Domain\Jobs\Actions\OverrideJobStatus' => $people,
        'App\Domain\Jobs\Actions\RemoveJobContact' => $untilGranted,
        // Přejmenování zakázky (zadání orchestrátora 8. 12. 2026): třídu zvolila implementace podle vzoru CreateJob a AddJobContact.
        'App\Domain\Jobs\Actions\RenameJob' => ['free_for_user'],
        // Místo realizace od zákazníka: zápis bez dopadu ven (#865).
        'App\Domain\Jobs\Actions\SetJobSite' => $free,
        // Paměť (#284, zakladatel 9. 11. 2026: „Schvaluji (Recommended)“): drobnosti zapíše a zapomene, kdo jedná za řemeslníka; zákazník nikdy.
        'App\Domain\Memories\Actions\ForgetMemory' => ['customer_never', 'free_for_user'],
        // Drobnost si parťák zapíše sám i v myšlení; odkaz zákazníka odmítne akce (zakladatel 21. 11. 2026, #1221: „Hranice jinde, akce volná (Recommended)“).
        'App\Domain\Memories\Actions\RememberMemory' => $free,
        // Zápisník (#299): věci řemeslníka samotného; zapíše je řemeslník nebo Bára za něj, zákazník nikdy, nic nejde ven.
        'App\Domain\Notebook\Actions\AddNotebookEntry' => $people,
        'App\Domain\Notebook\Actions\ChangeNotebookEntryState' => $people,
        // Připomínka Zápisníku v čas (#300): jen posune čas záznamu po upozornění; spouští ji plánovač jako systém, nic nejde ven.
        'App\Domain\Notebook\Actions\FireNotebookReminder' => $free,
        // Dokument (#2285): založení, úprava a zahození rozepsaného bez dopadu ven, jako předávací protokol; zákazník nikdy.
        'App\Domain\Papers\Actions\CreatePaper' => $people,
        'App\Domain\Papers\Actions\DiscardPaper' => $people,
        'App\Domain\Papers\Actions\EditPaper' => $people,
        // Záznam renderu PDF dokumentu a jeho selhání (#2286, vzor nabídky #2008): zapisuje jen systém (`system_required`).
        'App\Domain\Papers\Actions\RecordPaperRender' => $untilGranted,
        'App\Domain\Papers\Actions\RecordPaperRenderFailure' => $untilGranted,
        // Poslání dokumentu zákazníkovi (#2288): zakladatel 23. 12. 2026 „Napřed karta, dohodou lze povolit (Doporučeno)“; zákazník nikdy.
        'App\Domain\Papers\Actions\ReleasePaper' => $settings,
        'App\Domain\People\Actions\AddPersonIdentifier' => $people,
        'App\Domain\People\Actions\AddPersonRole' => $people,
        'App\Domain\People\Actions\CreatePerson' => $people,
        // Dočištění schváleného výmazu po tazích, které při něm běžely (#1569); volá ho jen systém.
        'App\Domain\People\Actions\EraseLateWrites' => ['always_confirm', 'customer_never'],
        // Výmaz osobních údajů (#296, zakladatel 25. 11. 2026: „Bára kartou s Face ID“): vždy potvrzení řemeslníka, zákazník nikdy.
        'App\Domain\People\Actions\ErasePerson' => ['always_confirm', 'customer_never'],
        // Totéž ze schválené karty (#1568); „na povolení“ plyne z podpisu, platí přísnější.
        'App\Domain\People\Actions\EraseSignedPerson' => ['always_confirm', 'confirm_until_granted', 'customer_never'],
        // Sloučení lidí (#1110, #240): vždy potvrzení řemeslníka, zákazník nikdy.
        'App\Domain\People\Actions\MergePersons' => ['always_confirm', 'customer_never'],
        'App\Domain\People\Actions\NamePerson' => $people,
        // Stížnost příjemce u poskytovatele (#1594, review): signál poskytovatele, zapisuje jen systém z ověřeného webhooku
        // jako doručenku (`RecordDispatch`); jiného aktéra akce odmítne (`system_required`).
        'App\Domain\People\Actions\RecordIdentifierComplaint' => $untilGranted,
        'App\Domain\People\Actions\RecordPersonNameForms' => $people,
        // Jméno a kontakt z výlohy (#804): neověřené, nikam se nespojí ani nepošle. Známý zákazník ze svého čísla
        // (#1996, zakladatel „Ano, u známého“): kontakt se přidá a platí hned, jméno jen výslovnou opravou, nic se nemaže.
        'App\Domain\People\Actions\RecordUnverifiedContact' => $free,
        // Odebrání kontaktu a role (#1566, #1562): stejné jako přidání, zápis bez dopadu ven, zákazník nikdy.
        'App\Domain\People\Actions\RemovePersonIdentifier' => $people,
        'App\Domain\People\Actions\RemovePersonRole' => $people,
        'App\Domain\People\Actions\ResolveSender' => $people,
        // Zákaz kontaktu (#1038): přání zákazníka o něm samém, nic ven nepošle, řemeslníkovi nic nebere.
        'App\Domain\People\Actions\SetContactRefusal' => $free,
        // Fakturační údaje člověka (#48, koordinátor 23. 11. 2026): zapisuje řemeslník, Bára jen s potvrzením, zákazník nikdy.
        'App\Domain\People\Actions\SetPersonBillingDetails' => $settings,
        // Přání kanálu (#1996, zakladatel „Zapíše rovnou“): přání člověka o něm samém, vybírá jen mezi jeho kontakty.
        'App\Domain\People\Actions\SetPreferredChannel' => $free,
        // Mluvím jen já (#182): mění samostatnost parťáka, parťák ji jen navrhne.
        'App\Domain\People\Actions\SetReplyMode' => $always,
        // Zápis fakturačních údajů z podepsané karty, která mění IČO (#1572).
        'App\Domain\People\Actions\SetSignedPersonBillingDetails' => $settings,
        // Hovor ze služby voice (#255): zapisuje jen systém, ven nic nejde.
        'App\Domain\PhoneCalls\Actions\RecordPhoneCall' => ['customer_never', 'free'],
        // Ceník (#25): přidání je nepotvrzené, bez dopadu ven; potvrzení a změna ceny jsou změna ceníku s podpisem.
        'App\Domain\PriceList\Actions\AddPriceListItem' => $people,
        'App\Domain\PriceList\Actions\ChangePriceListItemPrice' => $settings,
        'App\Domain\PriceList\Actions\ConfirmPriceListItem' => $settings,
        // Ceník z fotky (#63, zakladatel 22. 12. 2026: „Jedna karta, jeden podpis (Doporučeno)“): seznam potvrdí jeden podpis,
        // nepotvrzenou položku ze seznamu vyřadí Bára na větu řemeslníka; uložené čtení fotky ven nic neříká.
        'App\Domain\PriceList\Actions\ConfirmPriceListItems' => $settings,
        // Ceník (#525, zakladatel 25. 11. 2026): nepotvrzenou položku Bára opraví sama, potvrzenou vyřadí kartou s Face ID;
        // vyřazení nepotvrzené jde stejnou akcí s podpisem (rozhodla implementace).
        'App\Domain\PriceList\Actions\CorrectPriceListItem' => $people,
        'App\Domain\PriceList\Actions\DiscardPriceListItem' => $people,
        // Úprava potvrzené položky (#525, zakladatel 8. 12. 2026: „Nová akce pro změnu názvu, jednotky nebo DPH potvrzené položky, s podpisem jako změna ceny.“).
        'App\Domain\PriceList\Actions\EditConfirmedPriceListItem' => $settings,
        'App\Domain\PriceList\Actions\RecordPricePhoto' => $people,
        'App\Domain\PriceList\Actions\RetirePriceListItem' => $settings,
        // Kartu z pokynu řemeslníka vyřídí dohoda (#1613 část C, zakladatel 8. 12. 2026: „Kartu schválí dohoda (Doporučeno)“):
        // sama nic neposílá, jestli dohoda platí, rozhodne akce bránou dohod; třídu rizika zvolila implementace jako u odpovědi větou.
        'App\Domain\Proposals\Actions\AnswerCardByAgreement' => ['free_for_user'],
        // Odpověď na kartu termínu větou (#1604): totéž jako ťuknutí, řemeslník to řekl sám; sama nic neposílá.
        'App\Domain\Proposals\Actions\AnswerCardBySentence' => ['free_for_user'],
        // Zavření předání v rozhovoru (#616): sama nic neposílá, jedná jen ten, kdo jedná za uživatele.
        'App\Domain\Proposals\Actions\AnswerInConversation' => ['free_for_user'],
        'App\Domain\Proposals\Actions\AnswerProposal' => $always,
        'App\Domain\Proposals\Actions\AnswerSignedProposal' => ['always_confirm', 'confirm_until_granted'],
        'App\Domain\Proposals\Actions\ConfirmCancel' => $always,
        'App\Domain\Proposals\Actions\DeferFollowUp' => $untilGranted,
        'App\Domain\Proposals\Actions\FollowUpProposal' => $untilGranted,
        'App\Domain\Proposals\Actions\RaiseProposal' => $free,
        // Výsledek karty s přesuny víc termínů (#1611) zapisuje příkaz po schválení jako krok řetězu, nic sám nemění ani neposílá.
        'App\Domain\Proposals\Actions\RecordAppointmentMoves' => $untilGranted,
        // Krok řetězu schválení (#352, D7) zapisuje exekutor stejně jako vyřízení návrhu.
        'App\Domain\Proposals\Actions\RecordCommandStep' => $untilGranted,
        // Nahrazení karty po úpravě položek řemeslníkem (#2055) spojuje stažení a založení nástupce jako u otázky (#397).
        'App\Domain\Proposals\Actions\ReplaceEditedCard' => $free,
        // Žádost o podpis z věty (#1810, zakladatel 6. 12. 2026: „Věta + Face ID“): nic neschválí ani neposílá; třídu zvolila
        // implementace jako u odpovědi větou.
        'App\Domain\Proposals\Actions\RequestSignature' => ['free_for_user'],
        'App\Domain\Proposals\Actions\RestoreProposal' => $free,
        'App\Domain\Proposals\Actions\SettleProposal' => $untilGranted,
        // Nahrazení čekající otázky (#397) spojuje dvě volné akce, bez dopadu ven.
        'App\Domain\Proposals\Actions\SupersedeProposal' => $free,
        'App\Domain\Proposals\Actions\WithdrawProposal' => $free,
        // Nabídka (#273): koncept bez dopadu ven jako data uživatele; odeslání je závazek na povolení,
        // vždy s podpisem zařízení, který povolení nenahradí (zakladatel 21. 11. 2026: „Podpis vždy“).
        'App\Domain\Quotes\Actions\AcceptQuote' => $untilGranted,
        'App\Domain\Quotes\Actions\CreateQuote' => $people,
        // Odmítnutí zákazníkem (#1542) jako přijetí; smazání neodeslaného konceptu jako koncept; stažení odeslané
        // nabídky (#1541) mění, co platí pro zákazníka, proto na povolení jako nastavení (rozhodnutí implementátora 8. 12. 2026).
        'App\Domain\Quotes\Actions\DeclineQuote' => $untilGranted,
        'App\Domain\Quotes\Actions\DeleteQuoteDraft' => $people,
        // Zahození neodeslané úpravy odeslané nabídky (zakladatel 25. 12. 2026) jako úprava sama: zákazník ji neviděl.
        'App\Domain\Quotes\Actions\DiscardQuoteEdit' => $people,
        'App\Domain\Quotes\Actions\EditQuote' => $people,
        // Záznam renderu PDF odeslané verze a jeho selhání (#2008, vzor #1952): zapisuje jen systém (`system_required`).
        'App\Domain\Quotes\Actions\RecordQuoteRender' => $untilGranted,
        'App\Domain\Quotes\Actions\RecordQuoteRenderFailure' => $untilGranted,
        'App\Domain\Quotes\Actions\SendQuote' => $settings,
        'App\Domain\Quotes\Actions\WithdrawQuote' => $settings,
        'App\Domain\Rooms\Actions\AssignRoom' => ['always_confirm', 'customer_never'],
        // Místnost člověka pro první zprávu na zapsaný kontakt (#1921): sama nic neposílá, zprávu zařadí až `QueueMessage`
        // se svou třídou rizika; volná jako příjem zprávy, strana zákazníka ji nezakládá nikdy (review #1924, 11. 12. 2026).
        'App\Domain\Rooms\Actions\OpenPersonRoom' => ['customer_never', 'free'],
        'App\Domain\Rooms\Actions\ReceiveMessage' => $free,
        // Ukázková místnost pro demo:seed (#1187): jako ukázkový kalendář; zapisuje jen systém.
        'App\Domain\Rooms\Actions\RecordDemoRoom' => $settings,
        'App\Domain\Rooms\Actions\SettleAssignmentReturn' => $free,
        // Výsledek karantény příchozí zprávy z jobu (#1758); zapisuje jen systém.
        'App\Domain\Rooms\Actions\SettleQuarantine' => $free,
        'App\Domain\Rooms\Actions\UnassignRoom' => ['always_confirm', 'customer_never'],
        // Vlákno, předmět a přílohy příchozího e-mailu u zprávy (#242): zapisuje jen příjem e-mailu, nic neposílá.
        'App\Domain\Rooms\EmailThreads\RecordInboundEmail' => $untilGranted,
        'App\Domain\Rooms\Outbound\Actions\ClaimMessage' => $untilGranted,
        'App\Domain\Rooms\Outbound\Actions\QueueMessage' => $untilGranted,
        'App\Domain\Rooms\Outbound\Actions\RecordDispatch' => $untilGranted,
        'App\Domain\Rooms\Outbound\Actions\RecordLookup' => $untilGranted,
        // Předmět e-mailu (#2006): zapisuje jen dispečer při odeslání, podoba zprávy v kanálu, nic dalšího neposílá.
        'App\Domain\Rooms\Outbound\Actions\RecordSubject' => $untilGranted,
        // Úsudek nad „Poslat znovu?“ (#199): o novém pokusu rozhodl řemeslník souhlasem, stažení nic neposílá.
        'App\Domain\Rooms\Outbound\Actions\RequeueJudgedMessage' => ['request_until_granted'],
        'App\Domain\Rooms\Outbound\Actions\RequeueMessage' => $untilGranted,
        'App\Domain\Rooms\Outbound\Actions\RequeueOverInitiatedLimit' => $untilGranted,
        'App\Domain\Rooms\Outbound\Actions\UndoMessage' => $settings,
        'App\Domain\Rooms\Outbound\Actions\WithdrawJudgedMessage' => $free,
        // Zastavení zařazených odpovědí tahu po vrácení přiřazení (#692): nic neodešle, jen stáhne.
        'App\Domain\Rooms\Outbound\Actions\WithdrawTurnReplies' => $free,
        'App\Domain\Rooms\Outbound\RefuseOutbound' => $free,
        'App\Domain\Rooms\Outbound\Settings\SetInitiationWindow' => $always,
        'App\Domain\Rooms\Outbound\Settings\SetWeekendReminders' => $always,
        // Znění šablony zprávy (#56): nastavení firmy po souhlasu řemeslníka, zákazník ho nezmění nikdy.
        'App\Domain\Rooms\Outbound\TemplateWordings\SetTemplateWording' => $settings,
        'App\Domain\Rules\Actions\AdoptRuleTemplates' => $always,
        'App\Domain\Rules\Actions\AgreeRule' => $always,
        // Povolení peněz s podpisem (#1617): změna vlastních pravidel parťáka vždy na potvrzení, podpis přidá druhou třídu.
        'App\Domain\Rules\Actions\AgreeSignedRule' => ['always_confirm', 'confirm_until_granted'],
        // Samovypnutí dohody (#1219): jedná jen systém po třech zahozených krocích, parťák ho nevolá; jen ubírá, co Bára smí.
        'App\Domain\Rules\Actions\DisableRule' => $free,
        // Ukončení dohody (#1616): zakladatel u ticketu „Vždy s potvrzením“; změna vlastních pravidel parťáka jako potvrzení dohody.
        'App\Domain\Rules\Actions\EndRule' => $always,
        'App\Domain\Steps\Actions\RecordStep' => $free,
        'App\Domain\Steps\Actions\UpdateStepResult' => $free,
        // Předplatné (#317): vzniká s firmou jako ostatní kroky registrace, období platby je nastavení firmy.
        'App\Domain\Subscriptions\Actions\ChooseBillingPeriod' => $settings,
        // Přijatá platba (#319): fakt od poskytovatele, zapisuje jen systém z ověřeného webhooku (`system_required`); zákazník nikdy.
        // Neprošlá platba a úsporný režim po lhůtách (#320): jen systém, jako přijatá platba.
        'App\Domain\Subscriptions\Actions\RecordArrearsNotice' => ['always_confirm', 'customer_never'],
        'App\Domain\Subscriptions\Actions\RecordFailedPayment' => ['always_confirm', 'customer_never'],
        'App\Domain\Subscriptions\Actions\RecordPeriodPayment' => ['always_confirm', 'customer_never'],
        'App\Domain\Subscriptions\Actions\RestrictUnpaid' => ['always_confirm', 'customer_never'],
        // Strop doplatku (#1637): peníze předplatného, vždy s podpisem jako základ ceny firmy.
        'App\Domain\Subscriptions\Actions\SetOverageCap' => $settings,
        'App\Domain\Subscriptions\Actions\StartSubscription' => $always,
    ];
}

it('každý typ akce nad daty firmy deklaruje přesně schválené třídy rizika', function () {
    $declared = [];

    foreach (ActionTypes::company() as $type) {
        $classes = array_map(fn (RiskClass $class) => $class->name(), app(RiskClasses::class)->of($type));
        sort($classes);
        $declared[$type] = $classes;
    }
    ksort($declared);

    expect($declared)->toBe(approvedActionClasses());
});

it('test souladu: rozhodnutí za běhu u každého typu akce odpovídá schválené tabulce', function (bool $granted) {
    GrantedAreas::install($granted);
    $mismatches = [];

    foreach (approvedActionClasses() as $type => $classes) {
        foreach (ApprovedRiskTable::actors() as $label => $actor) {
            $expected = ApprovedRiskTable::expected($classes, $label, $granted && ! is_a($type, WithoutArea::class, true));
            $actual = app(RiskPolicy::class)->decideFor($actor, $type, [])->verdict;

            if ($actual !== $expected) {
                $mismatches[] = "{$type} / {$label}: {$actual->value} místo {$expected->value}";
            }
        }
    }

    expect($mismatches)->toBe([]);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('žádná pevná hranice neodmítne toho, kdo jedná za uživatele; parťáka bez uživatele odmítne', function () {
    $company = ApprovedRiskTable::COMPANY;
    // Vzorek akcí, které hranice hlídají; nová hranice bez vzorku test shodí (níž).
    $samples = [
        new ConfirmAppointment('0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c10'),
        new HoldAppointment('0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c11', ApprovedRiskTable::USER, AppointmentKind::Work, []),
    ];
    $forUser = array_filter(ApprovedRiskTable::actors(), fn (Actor $actor) => $actor->actsForUser());
    /** @var list<HardLimit> $limits */
    $limits = iterator_to_array(app()->tagged(ActionsServiceProvider::HARD_LIMITS), false);
    $refusals = [];
    $guarded = [];

    foreach ($limits as $limit) {
        foreach ($samples as $action) {
            foreach ($forUser as $label => $actor) {
                if ($limit->check($actor, $action) !== null) {
                    $refusals[] = $limit::class.' / '.$action::class." / {$label}";
                }
            }
            if ($limit->check(Actor::assistant($company), $action) !== null) {
                $guarded[] = $limit::class;
            }
        }
    }

    expect(array_keys($forUser))->toBe(['řemeslník', 'parťák za uživatele'])
        ->and($limits)->not->toBe([])
        ->and($refusals)->toBe([])
        ->and(array_values(array_unique($guarded)))->toEqualCanonicalizing(array_map(fn (HardLimit $limit) => $limit::class, $limits));
});
