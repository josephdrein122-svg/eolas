<?php

namespace App\Providers;

use App\Communications\EmailProvider;
use App\Communications\NullEmailProvider;
use App\Communications\NullSmsProvider;
use App\Communications\NullTelephonyProvider;
use App\Communications\SmsProvider;
use App\Communications\TelephonyProvider;
use App\Enums\TaskStatus;
use App\Integrations\Brooms\BroomsClient;
use App\Integrations\Brooms\MockBroomsClient;
use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\HostedQuotes\HostedQuotesExchange;
use App\Integrations\HostedQuotes\HostedQuotesMotorQuotePermit;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Integrations\HostedQuotes\HostedQuotesSingleUsePermit;
use App\Integrations\HostedQuotes\HostedQuotesTransport;
use App\Integrations\HostedQuotes\SoapHostedQuotesTransport;
use App\Models\Brand;
use App\Models\Quotation;
use App\Models\Task;
use App\Services\Ai\AssistantDirectory;
use App\Services\Ionad\IonadAccessCode;
use App\Services\Motor\PrivateCarProvider;
use App\Services\Motor\PrivateCarWorkflow;
use App\Services\Quotes\QuotationSourcing;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(EmailProvider::class, NullEmailProvider::class);
        $this->app->bind(TelephonyProvider::class, NullTelephonyProvider::class);
        $this->app->bind(SmsProvider::class, NullSmsProvider::class);
        $this->app->bind(BroomsClient::class, MockBroomsClient::class);
        $this->app->bind(HostedQuotesTransport::class, SoapHostedQuotesTransport::class);
        $this->app->singleton(HostedQuotesEnumerationService::class);
        $this->app->singleton(PrivateCarProvider::class);
        $this->app->singleton(PrivateCarWorkflow::class);
        $this->app->singleton(HostedQuotesSingleUsePermit::class);
        $this->app->singleton(HostedQuotesMotorQuotePermit::class);
        $this->app->singleton(HostedQuotesExchange::class);
        $this->app->singleton(HostedQuotesSettings::class);
    }

    public function boot(): void
    {
        if ($this->app->environment('production', 'uat')) {
            URL::forceScheme('https');
        }

        Paginator::defaultView('pagination.eolas');

        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(5)->by(Str::transliterate(Str::lower((string) $request->input('email')).'|'.$request->ip()));
        });

        RateLimiter::for('mfa', function (Request $request) {
            return Limit::perMinute(5)->by((string) $request->session()->get('mfa.user_id', $request->ip()));
        });

        RateLimiter::for('ingest', function (Request $request) {
            return Limit::perMinute(60)->by((string) $request->ip());
        });

        RateLimiter::for('quote', function (Request $request) {
            return Limit::perMinute(30)->by((string) $request->ip());
        });

        RateLimiter::for('address', function (Request $request) {
            return Limit::perMinute(20)->by((string) $request->ip());
        });

        RateLimiter::for('portal', function (Request $request) {
            return Limit::perMinute(5)->by(Str::transliterate(Str::lower((string) $request->input('email')).'|'.$request->ip()));
        });

        RateLimiter::for('ionad', function (Request $request) {
            $token = (string) $request->bearerToken();

            return Limit::perMinute(30)->by(hash('sha256', $token).'|'.$request->ip());
        });

        RateLimiter::for('ionad-connect', function (Request $request) {
            return Limit::perMinute(10)->by((string) $request->ip());
        });

        RateLimiter::for('ionad-code', function (Request $request) {
            return Limit::perMinute(10)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('ionad-redeem', function (Request $request) {
            return Limit::perMinute(10)->by((string) $request->ip());
        });

        RateLimiter::for('motor-uat', function (Request $request) {
            return Limit::perMinute(12)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });
        RateLimiter::for('motor-catalogue', function (Request $request) {
            return Limit::perMinute(6)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        View::composer('layouts.app', function ($view): void {
            $user = auth()->user();
            $user?->loadMissing('roles');
            $shared = view()->shared('currentBrand');
            $brandId = Context::get('brand_id');
            $brand = $shared instanceof Brand ? $shared : (is_string($brandId) ? Brand::query()->find($brandId) : null);
            $onlinePrivateCar = $brand instanceof Brand && app(PrivateCarWorkflow::class)->mode($brand) === 'online';
            $navigation = collect(config('eolas.navigation'))
                ->map(function (array $section) use ($user, $onlinePrivateCar): array {
                    $section['items'] = collect($section['items'])
                        ->filter(function (array $item) use ($user, $onlinePrivateCar): bool {
                            if (($item['when'] ?? null) === 'online_private_car' && ! $onlinePrivateCar) {
                                return false;
                            }

                            return $item['permission'] === null || ($user?->hasPermission($item['permission']) ?? false);
                        })
                        ->values()
                        ->all();

                    return $section;
                })
                ->filter(fn (array $section): bool => count($section['items']) > 0)
                ->values()
                ->all();

            $view->with('navigation', $navigation);
            $view->with(
                'unreadNotifications',
                $user ? $user->recentUnreadNotifications() : collect(),
            );
            $view->with(
                'overdueTasks',
                $user ? Task::query()
                    ->where('assigned_user_id', $user->id)
                    ->whereNotNull('due_at')
                    ->where('due_at', '<', now())
                    ->whereNotIn('status', [TaskStatus::Completed, TaskStatus::Cancelled])
                    ->orderBy('due_at')
                    ->limit(5)
                    ->get() : collect(),
            );
            $view->with('assistants', $user ? app(AssistantDirectory::class)->availableTo($user) : []);
        });

        View::composer(['quotations.agent', 'quotations.private-car'], function ($view): void {
            $quotation = $view->getData()['quotation'] ?? null;
            $view->with('ionadCode', app(IonadAccessCode::class)->status($quotation instanceof Quotation ? $quotation : null));
            $section = $view->getData()['section'] ?? null;
            $sourcing = null;

            if ($quotation instanceof Quotation && $quotation->product?->code === 'private_car' && $section === 'overview') {
                $sourcing = app(QuotationSourcing::class)->present($quotation, auth()->user());
            }

            $view->with('sourcing', $sourcing);
        });

        View::composer('layouts.quote', function ($view): void {
            $brand = Brand::query()->where('code', config('quote.brand_code', 'RIV'))->first();
            $view->with('quoteBrandName', $brand?->name ?? 'Riviera');
        });
    }
}
