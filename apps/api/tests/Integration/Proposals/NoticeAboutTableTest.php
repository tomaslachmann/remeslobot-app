<?php

use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\Informing\InformTradesman;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rules;

/*
 * Schválená tabulka „oznámení → oblast“ (#2539, zakladatel 31. 12. 2026): každé místo v kódu, které oznámení zakládá, co
 * o něm říká a jak se o něm řemeslník dozví při „o ničem mi nedávej vědět“. Čte se přímo z kódu místa, takže záměna oblasti,
 * výjimky navíc i nové místo bez řádku test shodí. Karty a otázky (`About::card()`) tu nejsou, zní vždy (PR 3).
 *
 * `úkon` je oblast úkonu, který Bára právě udělala; co z ní plyne, drží `CombinedScopeGateNoticeTest` a
 * `WatcherOwnTextAgreementsTest`.
 */

uses(CleanDatabase::class);

const NOTICE_TABLE = [
    'app/Domain/Appointments/Confirmations/UndeliveredConfirmation.php' => ['vždy UnfinishedTask' => 'alert'],
    'app/Domain/Appointments/Consumers/UnconfirmedAppointments.php' => ['appointments' => 'log'],
    'app/Domain/Appointments/Notices/SkippedChangeNotice.php' => ['appointments' => 'log'],
    'app/Domain/Assistant/Decisions/ExecuteAndNotify/ExecuteAndNotifyDecision.php' => ['bez oblasti' => 'log', 'úkon' => 'podle úkonu'],
    'app/Domain/Assistant/FollowUp/LeftWaiting/UnsentWillReply.php' => ['vždy UnfinishedTask' => 'alert'],
    'app/Domain/Assistant/FollowUp/UnrelayedAnswer.php' => ['vždy UnfinishedTask' => 'alert'],
    'app/Domain/Assistant/Modes/Customer/EnquiryCard/TurnEnquiryCards.php' => ['bez oblasti, čeká' => 'quiet'],
    'app/Domain/Assistant/Modes/Watcher/Cues/CollisionRetries/CollisionRetries.php' => ['vždy CustomerWaiting' => 'alert'],
    'app/Domain/Assistant/Modes/Watcher/Resends/UnjudgedResendNotice.php' => ['vždy UnfinishedTask' => 'alert'],
    'app/Domain/Assistant/Outage/ModelOutage.php' => ['jen v aplikaci' => 'quiet'],
    'app/Domain/Assistant/Rejections/AnnounceDisabledAgreement.php' => ['jen v aplikaci' => 'quiet'],
    'app/Domain/Assistant/Subjects/Room/ReturnedEnquiries.php' => ['bez oblasti, čeká' => 'quiet'],
    'app/Domain/Assistant/Subjects/Room/RoomUnassignmentSettlement.php' => ['bez oblasti' => 'log'],
    'app/Domain/Assistant/Tools/AgreedTime/Cancel/CancelAgreedTimeTool.php' => ['appointments' => 'log'],
    'app/Domain/Assistant/Tools/AgreedTime/Change/ChangeAppointmentTimeTool.php' => ['appointments' => 'log'],
    'app/Domain/Assistant/Tools/ConfirmOfferedTime/ConfirmOfferedTimeTool.php' => ['appointments' => 'log'],
    'app/Domain/Assistant/Tools/NotifyTradesman/NotifyTradesmanTool.php' => ['bez oblasti' => 'log'],
    'app/Domain/Assistant/Tools/OpenPersonRoom/OpenPersonRoomTool.php' => ['vždy AskedFor' => 'alert'],
    'app/Domain/Assistant/Tools/QuoteAcceptanceLink/SendQuoteAcceptanceLinkTool.php' => ['bez oblasti' => 'log'],
    'app/Domain/Assistant/Tools/ReplyCustomer/Link/ReplyLink.php' => ['bez oblasti' => 'log'],
    'app/Domain/Assistant/Tools/ReplyCustomer/Rechecks/LostSupport/LostSupportNotice.php' => ['vždy UnfinishedTask' => 'alert'],
    'app/Domain/Assistant/Tools/ReplyCustomer/Unsent/UnsentReplyNotice.php' => ['vždy UnfinishedTask' => 'alert'],
    'app/Domain/Assistant/Tools/SaveCustomerContact/SaveCustomerContactTool.php' => ['bez oblasti' => 'log'],
    'app/Domain/Assistant/Tools/TurnQuestion.php' => ['bez oblasti' => 'log'],
    'app/Domain/Assistant/Tools/WithdrawHeldTime/WithdrawHeldTimeTool.php' => ['appointments' => 'log'],
    'app/Domain/Assistant/Tools/WriteCustomer/OwnTextAgreement.php' => ['úkon' => 'podle úkonu'],
    'app/Domain/Documents/Messages/Reminder/Outdated/OutdatedReminderNotices.php' => ['vždy UnfinishedTask' => 'alert'],
    'app/Domain/Documents/Rendering/RenderDocumentPdf.php' => ['bez oblasti' => 'log'],
    'app/Domain/Documents/Rendering/RenderFailures.php' => ['vždy UnfinishedTask' => 'alert'],
    'app/Domain/Evals/Kinds/Turn/Fixtures/Waiting/ProposalSeeds.php' => ['bez oblasti' => 'log'],
    'app/Domain/Exports/AnnounceExport.php' => ['vždy UnfinishedTask' => 'alert', 'vždy AskedFor' => 'alert'],
    'app/Domain/Exports/MonthlyPack/MonthlyPackDelivery.php' => ['vždy UnfinishedTask' => 'alert'],
    'app/Domain/Files/Internal/ScanNotices.php' => ['vždy UnfinishedTask' => 'alert', 'bez oblasti' => 'log'],
    'app/Domain/HandoverProtocols/Messages/UnsentHandoverNotice.php' => ['vždy UnfinishedTask' => 'alert'],
    'app/Domain/HandoverProtocols/Pdf/RenderHandoverPdf.php' => ['bez oblasti' => 'log'],
    'app/Domain/Notebook/Reminders/SendReminders.php' => ['vždy AskedFor' => 'alert'],
    'app/Domain/Papers/Pdf/RenderPaperPdf.php' => ['papers' => 'log', 'vždy AskedFor' => 'alert'],
    'app/Domain/Papers/Sending/Outdated/OutdatedPaperNotices.php' => ['vždy UnfinishedTask' => 'alert'],
    'app/Domain/Proposals/Commands/ConfirmAppointment/Returned/ReturnedAppointment.php' => ['appointments' => 'log'],
    'app/Domain/Proposals/Commands/SendAccountantPack/OfferMonthlyPack.php' => ['vždy AskedFor' => 'alert', 'vždy UnfinishedTask' => 'alert', 'úkon' => 'podle úkonu'],
    'app/Domain/Quotes/Messages/Outdated/OutdatedQuoteNotices.php' => ['vždy UnfinishedTask' => 'alert'],
    'app/Domain/Quotes/Pdf/RenderQuotePdf.php' => ['bez oblasti' => 'log'],
    'app/Domain/Users/Devices/AnnounceNewDevice.php' => ['vždy AccountSecurity' => 'alert'],
];

/**
 * Co o oznámení říká místo s kódem `$code`: popis => {@see About}, u úkonu `null`.
 *
 * @return array<string, About|null>
 */
function noticeAbouts(string $path, string $code): array
{
    preg_match_all('/(?<!\w)About::(?!card\b)(?<how>\w+)(?<what>\((?:[^()]++|(?&what))*\))(?<waits>->waiting\(\))?/', $code, $found, PREG_SET_ORDER);
    $abouts = [];
    foreach ($found as $one) {
        ['how' => $how, 'what' => $what] = $one;
        preg_match_all('/AlwaysAlert::(\w+)/', $what, $reasons);
        $abouts += match ($how) {
            'areaOf' => noticeArea($path, $code, substr($what, 1, -strlen('::class)'))),
            'always' => array_combine(array_map(fn (string $case): string => "vždy {$case}", $reasons[1]), array_map(fn (string $case): About => About::always(constant(AlwaysAlert::class."::{$case}")), $reasons[1])),
            'noArea' => ($one['waits'] ?? '') === '' ? ['bez oblasti' => About::noArea()] : ['bez oblasti, čeká' => About::noArea()->waiting()],
            'inApp' => ['jen v aplikaci' => About::inApp()],
            'acts' => ['úkon' => null],
        };
    }

    return $abouts;
}

/** @return array<string, About> oblast akce `$class`, jak ji místo `$path` jmenuje */
function noticeArea(string $path, string $code, string $class): array
{
    $type = preg_match('/^use ([\w\\\\]+\\\\'.$class.');$/m', $code, $import) === 1 ? $import[1] : substr(PhpFiles::classOf($path), 0, (int) strrpos(PhpFiles::classOf($path), '\\'))."\\{$class}";

    return [(string) app(ActionAreas::class)->of($type)?->name() => About::areaOf($type)];
}

/** @return array<string, string> místa, která o oznámení něco říkají: cesta => kód bez komentářů */
function noticePlaces(): array
{
    return array_filter(
        array_map(PhpFiles::withoutComments(...), PhpFiles::under('app')),
        fn (string $code, string $path): bool => ! str_starts_with($path, 'app/Domain/Proposals/Informing/') && preg_match('/(?<!\w)About::(?!card\b)\w+\(/', $code) === 1,
        ARRAY_FILTER_USE_BOTH,
    );
}

it('místo říká o oznámení to, co schválená tabulka, a při „o ničem“ se o něm řemeslník dozví podle ní', function (string $path) {
    $company = Companies::create('Hájek podlahy');
    Rules::written($company, 'notify', 'company', $company->id, ['mode' => 'log']);
    $abouts = noticeAbouts($path, noticePlaces()[$path] ?? '');

    $informs = CompanyContext::run($company->id, fn (): array => array_map(fn (?About $about): string => $about === null ? 'podle úkonu' : app(InformTradesman::class)->of($about, null, waits: false)->value, $abouts));

    expect($informs)->toEqual(NOTICE_TABLE[$path]);
})->with(array_keys(NOTICE_TABLE));

it('každé místo, které oznámení zakládá, je v tabulce', function () {
    expect(array_keys(noticePlaces()))->toEqualCanonicalizing(array_keys(NOTICE_TABLE));
});
