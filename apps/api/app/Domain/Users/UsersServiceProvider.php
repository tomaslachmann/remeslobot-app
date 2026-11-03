<?php

namespace App\Domain\Users;

use App\Domain\Users\Consents\AiAssistant\AiAssistantConsent;
use App\Domain\Users\Consents\Consents;
use App\Domain\Users\Consents\Terms\TermsConsent;
use App\Domain\Users\Console\PruneSignInRecordsCommand;
use App\Domain\Users\Methods\Apple\AppleMethod;
use App\Domain\Users\Methods\Google\GoogleMethod;
use App\Domain\Users\Methods\Phone\PhoneMethod;
use App\Domain\Users\Methods\SignInMethods;
use Illuminate\Support\ServiceProvider;

/** Modul uživatelů: přihlášení, tokeny, zařízení a souhlasy (#13). */
final class UsersServiceProvider extends ServiceProvider
{
    /** Způsoby přihlášení se registrují pod tímto tagem. */
    public const string SIGN_IN_METHODS = 'users.sign_in_methods';

    /** Povinné souhlasy při registraci se registrují pod tímto tagem. */
    public const string CONSENTS = 'users.consents';

    public function register(): void
    {
        $this->app->tag([PhoneMethod::class, AppleMethod::class, GoogleMethod::class], self::SIGN_IN_METHODS);
        SignInMethods::bind($this->app, self::SIGN_IN_METHODS);

        $this->app->tag([TermsConsent::class, AiAssistantConsent::class], self::CONSENTS);
        Consents::bind($this->app, self::CONSENTS);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([PruneSignInRecordsCommand::class]);
        }
    }
}
