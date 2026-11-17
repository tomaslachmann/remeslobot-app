<?php

namespace App\Domain\Push;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Push\Categories\Approval\ApprovalPush;
use App\Domain\Push\Categories\Notice\NoticePush;
use App\Domain\Push\Categories\PushCategories;
use App\Domain\Push\Categories\PushCategory;
use App\Domain\Push\Categories\Question\QuestionPush;
use App\Domain\Push\Consumers\NotifyTradesman;
use App\Domain\Push\Gateways\Apns\ApnsGateway;
use App\Domain\Push\Gateways\Fcm\FcmGateway;
use App\Domain\Push\Gateways\PushGateways;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/** Modul push oznámení: brány platforem a kategorie podle druhu návrhu jako moduly v registrech. Nová platforma = nový modul a registrace tady. */
final class PushServiceProvider extends ServiceProvider
{
    /** Brány push ({@see PushGateway}). */
    public const string GATEWAYS = 'push.gateways';

    /** Kategorie oznámení podle druhu návrhu ({@see PushCategory}). */
    public const string CATEGORIES = 'push.categories';

    public function register(): void
    {
        $this->app->tag([ApnsGateway::class, FcmGateway::class], self::GATEWAYS);
        PushGateways::bind($this->app, self::GATEWAYS);

        $this->app->tag([NoticePush::class, QuestionPush::class, ApprovalPush::class], self::CATEGORIES);
        PushCategories::bind($this->app, self::CATEGORIES);
        // Druh návrhu bez kategorie je chyba registrace, ne až prvního oznámení.
        $this->app->afterResolving(PushCategories::class, fn (PushCategories $categories, Application $app) => $categories->assertCovers($app->make(ProposalTypes::class)));

        $this->app->tag([NotifyTradesman::class], EventsServiceProvider::CONSUMERS);
    }
}
