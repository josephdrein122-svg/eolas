<?php

namespace App\Http\Controllers;

use App\Models\ApprovedLoginLocation;
use App\Models\User;
use App\Services\Security\ClientAddress;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ApprovedLoginLocationController extends Controller
{
    public function store(Request $request, ClientAddress $addresses): RedirectResponse
    {
        $this->authorize('create', User::class);
        $location = ApprovedLoginLocation::query()->create($this->attributes($request, $addresses) + [
            'created_by' => $request->user()->id,
        ]);

        return back()->with('status', $location->location_name.' is an approved login location.');
    }

    public function update(Request $request, ApprovedLoginLocation $location, ClientAddress $addresses): RedirectResponse
    {
        $this->authorize('create', User::class);
        $location->fill($this->attributes($request, $addresses, $location))->save();

        return back()->with('status', 'Approved login location updated.');
    }

    public function destroy(ApprovedLoginLocation $location): RedirectResponse
    {
        $this->authorize('create', User::class);
        $name = $location->location_name;
        $location->delete();

        return back()->with('status', $name.' was removed from approved login locations.');
    }

    /**
     * @return array{location_name: string, public_ip: string, status: string}
     */
    private function attributes(Request $request, ClientAddress $addresses, ?ApprovedLoginLocation $current = null): array
    {
        $normalised = $addresses->normalise($request->string('public_ip')->toString());

        if ($normalised === '' || ! $addresses->isPublic($normalised)) {
            throw ValidationException::withMessages([
                'public_ip' => 'Use the public IP address of the office, not a private or local address.',
            ]);
        }

        $request->merge(['public_ip' => $normalised]);
        $validated = $request->validate([
            'location_name' => ['required', 'string', 'max:120'],
            'public_ip' => ['required', 'ip', Rule::unique('approved_login_locations', 'public_ip')->ignore($current?->id)],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        return [
            'location_name' => $validated['location_name'],
            'public_ip' => $addresses->normalise($validated['public_ip']),
            'status' => $validated['status'],
        ];
    }
}
