<?php

declare(strict_types=1);

namespace Core45\Revolut;

use App\Models\Order;
use Core45\Payments\Enums\PaymentMethodId;
use Core45\Payments\PaymentMethodRegistry;
use Core45\Revolut\Console\ReconcileRevolutPaymentsCommand;
use Core45\Revolut\Console\RegisterRevolutWebhookCommand;
use Core45\Revolut\Contracts\RevolutClient;
use Core45\Revolut\Listeners\KeepRevolutOrderData;
use Core45\Revolut\Services\HttpRevolutClient;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class RevolutServiceProvider extends ServiceProvider
{
    public const string WEBHOOK_PATH = 'payment/revolut/webhook';

    /**
     * Whether all three credentials are set. A half-configured gateway must not take orders.
     */
    public static function isConfigured(): bool
    {
        return filled(config('revolut.secret_key'))
            && filled(config('revolut.public_key'))
            && filled(config('revolut.webhook_secret'));
    }

    /**
     * Whether a live shop is set up with the Revolut sandbox. Its payments bring no money, so
     * they are neither offered nor accepted there.
     */
    public static function isSandboxOnProduction(): bool
    {
        return (bool) config('revolut.sandbox') && app()->isProduction();
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/revolut.php', 'revolut');

        $this->app->bind(RevolutClient::class, HttpRevolutClient::class);
    }

    public function boot(): void
    {
        // extend() MUST run in boot(), not register(): the registry singleton is bound by
        // PaymentsCoreServiceProvider::register(), and providers load alphabetically, so
        // resolving it earlier would build a throwaway instance (see IngPayServiceProvider).
        $this->app->make(PaymentMethodRegistry::class)->extend(
            PaymentMethodId::Revolut->value,
            RevolutPaymentMethod::class,
            [
                'active' => (bool) config('revolut.active'),
                'show_on_frontend' => (bool) config('revolut.show_on_frontend'),
                'pos' => false,
            ],
        );

        $this->publishes([
            __DIR__.'/../config/revolut.php' => config_path('revolut.php'),
        ], 'revolut-config');

        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'revolut');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'revolut');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        Order::updating(static function (Order $order): void {
            app(KeepRevolutOrderData::class)->handle($order);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                ReconcileRevolutPaymentsCommand::class,
                RegisterRevolutWebhookCommand::class,
            ]);
        }

        // Also while the method is switched off at checkout: money already paid must still
        // reach its order. The lock expires after an hour, so a killed run cannot stop the
        // checks for a whole day.
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            if (filled(config('revolut.secret_key'))) {
                $schedule->command('revolut:reconcile')->everyFifteenMinutes()->withoutOverlapping(60);
            }
        });
    }
}
