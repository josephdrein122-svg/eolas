<?php

namespace App\Http\Middleware;

use App\Models\Brand;
use App\Models\Customer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCustomerPortal
{
    public function handle(Request $request, Closure $next): Response
    {
        $customer = Customer::withoutGlobalScopes()->find($request->session()->get('portal_customer_id'));

        if (! $customer instanceof Customer) {
            return redirect()->route('portal.login');
        }

        $request->attributes->set('portalCustomer', $customer);
        $brand = $customer->brand;

        if ($brand instanceof Brand && is_string($brand->logo_path) && $brand->logo_path !== '') {
            view()->share('portalBrandLogo', $brand->logo_path);
            view()->share('portalBrandName', $brand->name);
        }

        return $next($request);
    }
}
