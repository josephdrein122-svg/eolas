<?php

namespace App\Http\Controllers;

use App\Models\CoverStatement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CoverReviewController extends Controller
{
    public function update(Request $request, CoverStatement $coverStatement): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('documents.manage') || $request->user()->hasPermission('underwriters.manage') || $request->user()->hasPermission('products.configure'), 403);
        $data = $request->validate([
            'review_status' => ['required', 'in:approved,rejected'],
            'verdict' => ['required', 'in:verified,conditional,not_included,not_verified'],
            'statement' => ['required', 'string', 'max:2000'],
        ]);

        if ($data['review_status'] === 'approved' && $data['verdict'] === 'verified' && $data['statement'] === 'Not verified from the available documentation.') {
            return back()->withErrors(['statement' => 'A statement that is not verified cannot be approved as included.']);
        }

        $coverStatement->fill([
            'review_status' => $data['review_status'],
            'verdict' => $data['verdict'],
            'statement' => $data['statement'],
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ])->save();

        return back()->with('status', 'Cover statement '.$data['review_status'].'.');
    }
}
