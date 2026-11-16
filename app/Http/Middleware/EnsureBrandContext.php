<?php

namespace App\Http\Middleware;

use App\Models\Brand;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

class EnsureBrandContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        $requested = $request->session()->get('brand_id', $user->current_brand_id);
        $brand = null;
        $user->loadMissing('roles');

        if (is_string($requested) && $requested !== '') {
            $candidate = Brand::query()->find($requested);

            if ($candidate instanceof Brand && $user->canAccessBrand($candidate)) {
                $brand = $candidate;
            }
        }

        $brand ??= $user->defaultBrand();

        if (! $brand) {
            abort(403, 'No brand is assigned to this account.');
        }

        Context::add('brand_id', $brand->id);
        Context::add('brand_name', $brand->name);
        $request->session()->put('brand_id', $brand->id);

        if ($user->current_brand_id !== $brand->id) {
            $user->forceFill(['current_brand_id' => $brand->id])->save();
        }

        $fragment = $request->header('X-Eolas-Fragment') === 'quote';
        view()->share('currentBrand', $brand);
        view()->share('availableBrands', $fragment ? collect() : $user->accessibleBrands());
        view()->share(
            'unreadNotifications',
            $fragment ? collect() : $user->recentUnreadNotifications(),
        );

        return $next($request);
    }
}
