<?php

namespace App\Support;

use App\Models\Activity;
use Illuminate\Database\Eloquent\Builder;

class QuoteActivityKind
{
    public static function of(string $event): string
    {
        if (self::insurer($event)) {
            return 'insurer';
        }

        if (self::milestone($event)) {
            return 'milestone';
        }

        return 'edit';
    }

    public static function badge(string $event): string
    {
        return match ($event) {
            'quote.insurer_selected', 'quote.insurer_selection_changed' => 'Insurer selection',
            'quote.rated', 'motor_quote.rated' => 'Rating response',
            'quote.draft_saved', 'quote.requoted', 'quote.step' => 'Section saved',
            'quote.customer_updated' => 'Customer updated',
            'quotation.created', 'quote.started' => 'Quote started',
            'quote.note' => 'Note',
            default => 'Recorded',
        };
    }

    public static function tone(string $event): string
    {
        return match (self::of($event)) {
            'insurer' => 'is-green',
            'milestone' => 'is-blue',
            default => $event === 'quote.customer_updated' ? 'is-amber' : 'is-slate',
        };
    }

    public static function repeatable(string $event): bool
    {
        return $event === 'quote.draft_saved';
    }

    /**
     * @param  Builder<Activity>  $query
     */
    public static function constrain(Builder $query, string $kind): void
    {
        if ($kind === 'insurer') {
            $query->where(fn (Builder $query) => self::insurerConstraint($query));

            return;
        }

        if ($kind === 'milestone') {
            $query->where(fn (Builder $query) => self::milestoneConstraint($query))
                ->where(fn (Builder $query) => self::excludeInsurer($query));

            return;
        }

        if ($kind === 'edit') {
            $query->where(fn (Builder $query) => self::excludeInsurer($query))
                ->where(fn (Builder $query) => self::excludeMilestone($query));
        }
    }

    private static function insurer(string $event): bool
    {
        return str_contains($event, 'insurer')
            || str_contains($event, 'rated')
            || str_contains($event, 'rating')
            || str_starts_with($event, 'submission.')
            || str_starts_with($event, 'motor_quote.');
    }

    private static function milestone(string $event): bool
    {
        return in_array($event, ['quotation.created', 'quote.started', 'quote.converted', 'quote.abandoned', 'quote.imported'], true)
            || str_starts_with($event, 'payment.')
            || str_starts_with($event, 'policy.')
            || str_contains($event, 'handoff')
            || str_contains($event, 'purchase');
    }

    /**
     * @param  Builder<Activity>  $query
     */
    private static function insurerConstraint(Builder $query): void
    {
        $query->where('event', 'like', '%insurer%')
            ->orWhere('event', 'like', '%rated%')
            ->orWhere('event', 'like', '%rating%')
            ->orWhere('event', 'like', 'submission.%')
            ->orWhere('event', 'like', 'motor_quote.%');
    }

    /**
     * @param  Builder<Activity>  $query
     */
    private static function milestoneConstraint(Builder $query): void
    {
        $query->whereIn('event', ['quotation.created', 'quote.started', 'quote.converted', 'quote.abandoned', 'quote.imported'])
            ->orWhere('event', 'like', 'payment.%')
            ->orWhere('event', 'like', 'policy.%')
            ->orWhere('event', 'like', '%handoff%')
            ->orWhere('event', 'like', '%purchase%');
    }

    /**
     * @param  Builder<Activity>  $query
     */
    private static function excludeInsurer(Builder $query): void
    {
        $query->where('event', 'not like', '%insurer%')
            ->where('event', 'not like', '%rated%')
            ->where('event', 'not like', '%rating%')
            ->where('event', 'not like', 'submission.%')
            ->where('event', 'not like', 'motor_quote.%');
    }

    /**
     * @param  Builder<Activity>  $query
     */
    private static function excludeMilestone(Builder $query): void
    {
        $query->whereNotIn('event', ['quotation.created', 'quote.started', 'quote.converted', 'quote.abandoned', 'quote.imported'])
            ->where('event', 'not like', 'payment.%')
            ->where('event', 'not like', 'policy.%')
            ->where('event', 'not like', '%handoff%')
            ->where('event', 'not like', '%purchase%');
    }
}
