<?php

namespace App\Http\Controllers;

use App\Enums\InstructionCategory;
use App\Models\InsurerInstruction;
use App\Models\InsurerInstructionAcknowledgement;
use App\Models\Product;
use App\Models\Scheme;
use App\Services\Commercial\BrandProduct;
use App\Services\Commercial\ConfigurationAuditRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\Rule;

class InsurerInstructionController extends Controller
{
    public function store(Request $request, Product $product, BrandProduct $products, ConfigurationAuditRecorder $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('insurer_instructions.manage'), 403);
        $product = $products->find($product->id);
        $validated = $request->validate([
            'insurer_id' => ['nullable', 'exists:insurers,id'],
            'scheme_id' => ['nullable', 'exists:schemes,id'],
            'supersedes_id' => ['nullable', 'exists:insurer_instructions,id'],
            'category' => ['required', Rule::enum(InstructionCategory::class)],
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:5000'],
            'pinned' => ['nullable', 'boolean'],
            'requires_acknowledgement' => ['nullable', 'boolean'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'review_date' => ['nullable', 'date'],
        ]);

        if (! empty($validated['scheme_id'])) {
            abort_unless(Scheme::query()->whereKey($validated['scheme_id'])->where('product_id', $product->id)->exists(), 422);
        }

        $previous = null;

        if (! empty($validated['supersedes_id'])) {
            $previous = InsurerInstruction::query()->whereKey($validated['supersedes_id'])->where('product_id', $product->id)->first();
            abort_unless($previous instanceof InsurerInstruction, 422);
        }

        $instruction = InsurerInstruction::query()->create([
            ...$validated,
            'brand_id' => Context::get('brand_id'),
            'product_id' => $product->id,
            'pinned' => $request->boolean('pinned'),
            'requires_acknowledgement' => $request->boolean('requires_acknowledgement'),
            'status' => 'active',
            'created_by' => $request->user()->id,
        ]);

        if ($previous instanceof InsurerInstruction) {
            $previous->status = 'superseded';
            $previous->save();
            $audit->record($previous, 'instruction.supersede', ['status' => 'active'], ['status' => 'superseded'], null, $product->id);
        }

        $audit->record($instruction, 'instruction.create', null, $instruction->only(['title', 'category', 'status', 'pinned']), null, $product->id);

        return redirect()
            ->route('product-control.show', ['product' => $product, 'tab' => 'terms'])
            ->with('status', 'Instruction saved. The previous version was kept. No insurer premium was changed.');
    }

    public function acknowledge(Request $request, InsurerInstruction $instruction): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('insurer_instructions.acknowledge'), 403);
        abort_unless($instruction->status === 'active', 422);

        InsurerInstructionAcknowledgement::query()->updateOrCreate(
            ['insurer_instruction_id' => $instruction->id, 'user_id' => $request->user()->id],
            ['acknowledged_at' => now()],
        );

        return back()->with('status', 'Instruction acknowledged. This does not change the quotation price.');
    }
}
