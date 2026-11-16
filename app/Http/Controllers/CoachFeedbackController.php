<?php

namespace App\Http\Controllers;

use App\Models\AiCoachFeedback;
use App\Models\Brand;
use App\Support\PageSize;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;

class CoachFeedbackController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless(auth()->user()->hasPermission('manager.command_center.view'), 403);
        $brandId = Context::get('brand_id');

        return view('intelligence.coach-feedback', [
            'brand' => is_string($brandId) ? Brand::query()->find($brandId) : null,
            'rows' => AiCoachFeedback::query()->latest()->paginate(PageSize::from($request))->withQueryString(),
            'helpful' => AiCoachFeedback::query()->where('helpful', true)->count(),
            'unhelpful' => AiCoachFeedback::query()->where('helpful', false)->count(),
        ]);
    }
}
