<?php

namespace App\Domain\Users;

use App\Domain\Actions\SignatureVerifier;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Users\Codes\Channels\CodeChannels;
use App\Domain\Users\Codes\Channels\Email\EmailCodeChannel;
use App\Domain\Users\Codes\Channels\Sms\SmsCodeChannel;
use App\Domain\Users\Consents\AiAssistant\AiAssistantConsent;
use App\Domain\Users\Consents\Consents;
use App\Domain\Users\Consents\Terms\TermsConsent;
use App\Domain\Users\Console\PruneSignInRecordsCommand;
use App\Domain\Users\Console\RecordLegalTextsCommand;
use App\Domain\Users\Deletion\AccountDeletionChanged;
use App\Domain\Users\Deletion\EmailAccountDeletion;
use App\Domain\Users\Erasure\FollowUps\ErasureFollowUps;
use App\Domain\Users\Erasure\FollowUps\LastEmail\LastEmail;
use App\Domain\Users\LegalDocuments\LegalDocuments;
use App\Domain\Users\LegalDocuments\PrivacyNotice\PrivacyNotice;
use App\Domain\Users\LegalDocuments\PublishedTexts;
use App\Domain\Users\LegalDocuments\RegistrationScreen;
use App\Domain\Users\LegalDocuments\RegistrationTexts\RegistrationTexts;
use App\Domain\Users\Methods\Apple\AppleMethod;
use App\Domain\Users\Methods\Apple\RevokeAppleSignIn;
use App\Domain\Users\Methods\Google\GoogleMethod;
use App\Domain\Users\Methods\Phone\PhoneMethod;
use App\Domain\Users\Methods\SignInMethods;
use App\Domain\Users\Signatures\DeviceSignatures;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Modul uživatelů: přihlášení, tokeny, zařízení, souhlasy (#13), právní dokumenty (#176), rod účtu (#992) a pády jména účtu (#1060). */
final class UsersServiceProvider extends ServiceProvider
{
    /** Způsoby přihlášení se registrují pod tímto tagem. */
    public const string SIGN_IN_METHODS = 'users.sign_in_methods';

    /** Kanály ověřovacího kódu (SMS, e-mail) se registrují pod tímto tagem. */
    public const string CODE_CHANNELS = 'users.code_channels';

    /** Povinné souhlasy při registraci se registrují pod tímto tagem. */
    public const string CONSENTS = 'users.consents';

    /** Všechny právní dokumenty (souhlasy, informace o údajích, texty registrace) se registrují pod tímto tagem. */
    public const string LEGAL_DOCUMENTS = 'users.legal_documents';

    /** Co se má stát až po výmazu účtu (#1627), se registruje pod tímto tagem. */
    public const string ERASURE_FOLLOW_UPS = 'users.erasure_follow_ups';

    public function register(): void
    {
        $this->app->bind(SignatureVerifier::class, DeviceSignatures::class);
        $this->app->tag([AccountEnteredTrigger::class], EventsServiceProvider::CONSUMERS);
        $this->app->tag([PhoneMethod::class, AppleMethod::class, GoogleMethod::class], self::SIGN_IN_METHODS);
        SignInMethods::bind($this->app, self::SIGN_IN_METHODS);

        $this->app->tag([SmsCodeChannel::class, EmailCodeChannel::class], self::CODE_CHANNELS);
        CodeChannels::bind($this->app, self::CODE_CHANNELS);

        $this->app->tag([LastEmail::class, RevokeAppleSignIn::class], self::ERASURE_FOLLOW_UPS);
        ErasureFollowUps::bind($this->app, self::ERASURE_FOLLOW_UPS);

        $consents = [TermsConsent::class, AiAssistantConsent::class];
        $this->app->tag($consents, self::CONSENTS);
        Consents::bind($this->app, self::CONSENTS);

        $this->app->tag([...$consents, PrivacyNotice::class, RegistrationTexts::class], self::LEGAL_DOCUMENTS);
        LegalDocuments::bind($this->app, self::LEGAL_DOCUMENTS);
        // Znění políček, u kterých se souhlasy odškrtávají; ukládá se ke každému přijetí (#177).
        $this->app->singleton(RegistrationScreen::class, RegistrationTexts::class);
        $this->app->singleton(PublishedTexts::class, fn () => PublishedTexts::inRepository());
    }

    public function boot(): void
    {
        Event::listen(AccountDeletionChanged::class, EmailAccountDeletion::class);
        if ($this->app->runningInConsole()) {
            $this->commands([PruneSignInRecordsCommand::class]);
        }

        // Zápis otisků mění soubor v kódu: patří k vývoji nové verze, ne do produkce.
        if ($this->app->runningInConsole() && ! $this->app->isProduction()) {
            $this->commands([RecordLegalTextsCommand::class]);
        }
    }
}
