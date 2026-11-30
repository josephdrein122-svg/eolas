<?php

namespace App\Listeners;

use App\Models\BrokerReferral;
use App\Models\DiscountApproval;
use App\Models\Quotation;
use App\Services\Automation\AutomationEngine;
use Illuminate\Events\Dispatcher;

class AutomationSubscriber
{
    public function __construct(private AutomationEngine $engine) {}

    public function quotationCreated(Quotation $quotation): void
    {
        $this->engine->dispatchFor('quotation_created', $quotation);
        $this->engine->dispatchFor('lead_assigned', $quotation);
    }

    public function quotationUpdated(Quotation $quotation): void
    {
        if (! $quotation->wasChanged(['status', 'workflow_state'])) {
            return;
        }

        $this->engine->dispatchFor('quotation_updated', $quotation);

        if ($quotation->status->value === 'declined') {
            $this->engine->dispatchFor('quotation_lost', $quotation);
        }
    }

    public function approvalRequested(DiscountApproval $approval): void
    {
        $this->engine->dispatchFor('approval_requested', $approval);
    }

    public function approvalCompleted(DiscountApproval $approval): void
    {
        if ($approval->wasChanged('status') && $approval->status !== 'pending') {
            $this->engine->dispatchFor('approval_completed', $approval);
        }
    }

    public function referralCreated(BrokerReferral $referral): void
    {
        $this->engine->dispatchFor('referral_created', $referral);
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen('eloquent.created: '.Quotation::class, [self::class, 'quotationCreated']);
        $events->listen('eloquent.updated: '.Quotation::class, [self::class, 'quotationUpdated']);
        $events->listen('eloquent.created: '.DiscountApproval::class, [self::class, 'approvalRequested']);
        $events->listen('eloquent.updated: '.DiscountApproval::class, [self::class, 'approvalCompleted']);
        $events->listen('eloquent.created: '.BrokerReferral::class, [self::class, 'referralCreated']);
    }
}
