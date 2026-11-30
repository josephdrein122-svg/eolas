<?php

namespace App\Jobs;

use App\Models\Automation;
use App\Models\Scopes\BrandScope;
use App\Services\Automation\AutomationEngine;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;

class ExecuteAutomation implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public string $automationId,
        public string $subjectType,
        public string $subjectId,
    ) {}

    public function handle(AutomationEngine $engine): void
    {
        $automation = Automation::query()->withoutGlobalScopes()->find($this->automationId);
        $subject = $this->subject();

        if (! $automation instanceof Automation || ! $subject instanceof Model) {
            return;
        }

        $engine->execute($automation, $subject);
    }

    private function subject(): ?Model
    {
        if (! is_subclass_of($this->subjectType, Model::class)) {
            return null;
        }

        return $this->subjectType::query()->withoutGlobalScope(BrandScope::class)->find($this->subjectId);
    }
}
