<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Quotation;
use App\Models\Task;
use App\Support\PageSize;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        $status = $request->string('status')->toString();
        $notifications = $request->user()->notifications();

        return view('notifications.index', [
            'notifications' => $request->user()->notifications()->latest()
                ->when($status === 'unread', fn ($query) => $query->whereNull('read_at'))
                ->when($status === 'read', fn ($query) => $query->whereNotNull('read_at'))
                ->paginate(PageSize::from($request))
                ->withQueryString(),
            'status' => in_array($status, ['unread', 'read'], true) ? $status : '',
            'counts' => [
                'all' => (clone $notifications)->count(),
                'unread' => (clone $notifications)->whereNull('read_at')->count(),
                'read' => (clone $notifications)->whereNotNull('read_at')->count(),
            ],
        ]);
    }

    public function read(Request $request, string $notification): RedirectResponse
    {
        $item = $request->user()->notifications()->whereKey($notification)->firstOrFail();
        $item->markAsRead();

        return back();
    }

    public function open(Request $request, string $notification): RedirectResponse
    {
        $item = $request->user()->notifications()->whereKey($notification)->firstOrFail();
        $item->markAsRead();
        $path = $this->internalPath($item->data['url'] ?? null, $request);

        if ($path === null) {
            return redirect()->route('notifications.index');
        }

        $this->alignBrand($request, $path);

        return redirect()->to($path);
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        return back();
    }

    private function internalPath(mixed $url, Request $request): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }

        if (preg_match('#^(?!https?://).+://#i', $url) === 1) {
            return null;
        }

        if (str_starts_with($url, '/') && ! str_starts_with($url, '//') && ! str_starts_with($url, '/\\') && ! preg_match('#^/%2f#i', $url)) {
            return $url;
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host'], $parts['scheme']) || ! in_array($parts['scheme'], ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower((string) $parts['host']);
        $allowed = array_values(array_unique([strtolower($request->getHost()), 'localhost', '127.0.0.1']));

        if (! in_array($host, $allowed, true)) {
            return null;
        }

        $path = is_string($parts['path'] ?? null) ? $parts['path'] : '/';

        if (! str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '\\')) {
            return null;
        }

        $query = isset($parts['query']) && is_string($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';

        return $path.$query;
    }

    private function alignBrand(Request $request, string $path): void
    {
        $route = explode('?', $path, 2)[0];

        if (! preg_match('#^/(tasks|quotations|customers|policies)/([0-9a-z]{26})(?:/|$)#', $route, $matches)) {
            return;
        }

        $model = match ($matches[1]) {
            'tasks' => Task::class,
            'quotations' => Quotation::class,
            'customers' => Customer::class,
            'policies' => InsurancePolicy::class,
        };

        $record = $model::query()->withoutGlobalScopes()->find($matches[2]);
        $brandId = $record instanceof Model ? $record->getAttribute('brand_id') : null;

        if (! is_string($brandId) || $brandId === '' || $request->user()?->canAccessBrand($brandId) !== true) {
            return;
        }

        $request->session()->put('brand_id', $brandId);
    }
}
