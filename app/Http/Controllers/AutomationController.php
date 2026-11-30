<?php

namespace App\Http\Controllers;

use App\Enums\AutomationStatus;
use App\Models\Automation;
use App\Models\Brand;
use App\Models\Quotation;
use App\Services\Automation\AutomationCatalogue;
use App\Services\Automation\AutomationEngine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AutomationController extends Controller
{
    public function index(Request $request, AutomationCatalogue $catalogue): View
    {
        abort_unless($request->user()->hasPermission('automations.manage'), 403);
        $brand = Brand::query()->find(Context::get('brand_id'));

        if ($brand instanceof Brand) {
            $catalogue->install($brand);
        }

        return view('automations.index', [
            'automations' => Automation::query()->withCount('runs')->latest()->get(),
            'triggers' => AutomationEngine::TRIGGERS,
        ]);
    }

    public function edit(Request $request, Automation $automation): View
    {
        abort_unless($request->user()->hasPermission('automations.manage'), 403);

        return view('automations.edit', [
            'automation' => $automation,
            'runs' => $automation->runs()->latest('occurred_at')->limit(20)->get(),
            'triggers' => AutomationEngine::TRIGGERS,
            'preview' => session('automation_preview'),
        ]);
    }

    public function store(Request $request, AutomationEngine $engine): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('automations.manage'), 403);
        $data = $this->validated($request);
        $definition = $engine->definition($data);
        $automation = Automation::query()->create([
            'brand_id' => Context::get('brand_id'),
            'created_by' => $request->user()->id,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'status' => AutomationStatus::Draft,
            ...$definition,
        ]);

        return redirect()->route('automations.edit', $automation)->with('status', 'Automation saved as a draft. It is not running.');
    }

    public function update(Request $request, Automation $automation, AutomationEngine $engine): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('automations.manage'), 403);
        $data = $this->validated($request, true);
        $automation->fill([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'status' => AutomationStatus::from($data['status']),
            ...$engine->definition($data),
        ])->save();

        return back()->with('status', 'Automation saved.');
    }

    public function test(Request $request, Automation $automation, AutomationEngine $engine): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('automations.manage'), 403);
        $data = $request->validate(['quotation_id' => ['required', 'ulid']]);
        $quotation = Quotation::query()->findOrFail($data['quotation_id']);
        $preview = $engine->execute($automation, $quotation, preview: true);

        return back()->with('automation_preview', $preview)->with('status', 'Preview only. No task or message was created.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $withStatus = false): array
    {
        $rules = [];

        foreach ((array) $request->input('condition_field', []) as $index => $field) {
            if (! is_string($field) || $field === '') {
                continue;
            }

            $rules[] = [
                'field' => $field,
                'operator' => $request->input('condition_operator.'.$index, 'eq'),
                'value' => $request->input('condition_value.'.$index, ''),
            ];
        }

        $actions = [];

        foreach ((array) $request->input('action_type', []) as $index => $type) {
            if (! is_string($type) || $type === '') {
                continue;
            }

            $actions[] = [
                'type' => $type,
                'title' => $request->input('action_title.'.$index, 'Follow up {{reference}}'),
            ];
        }

        $payload = array_merge($request->all(), [
            'conditions' => [
                'operator' => $request->input('conditions_operator', 'and'),
                'rules' => $rules,
            ],
            'actions' => $actions,
        ]);
        $ruleset = [
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:1000'],
            'trigger_key' => ['required', 'string'],
            'hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'delay_minutes' => ['nullable', 'integer', 'min:0', 'max:10080'],
            'actions' => ['required', 'array', 'min:1'],
        ];

        if ($withStatus) {
            $ruleset['status'] = ['required', Rule::enum(AutomationStatus::class)];
        }

        $validated = validator($payload, $ruleset)->validate();
        $validated['conditions'] = $payload['conditions'];

        return $validated;
    }
}
