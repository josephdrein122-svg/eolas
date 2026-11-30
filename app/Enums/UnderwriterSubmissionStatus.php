<?php

namespace App\Enums;

enum UnderwriterSubmissionStatus: string
{
    case Draft = 'draft';
    case AwaitingResponse = 'awaiting_response';
    case InformationRequested = 'information_requested';
    case Referred = 'referred';
    case Quoted = 'quoted';
    case Declined = 'declined';
    case Expired = 'expired';
    case Accepted = 'accepted';
    case Withdrawn = 'withdrawn';
    case ClosedWithoutResponse = 'closed_without_response';
    case ResponseReceived = 'response_received';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::AwaitingResponse => 'Sent — Awaiting response',
            self::InformationRequested => 'More information requested',
            self::Referred => 'Responded — Referred',
            self::Quoted => 'Responded — Quoted',
            self::Declined => 'Responded — Declined',
            self::Expired => 'Expired',
            self::Accepted => 'Accepted',
            self::Withdrawn => 'Withdrawn',
            self::ClosedWithoutResponse => 'Closed without response',
            self::ResponseReceived => 'Response received — Awaiting review',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Quoted, self::Accepted => 'badge-success',
            self::Declined, self::Expired, self::Withdrawn, self::ClosedWithoutResponse => 'badge-danger',
            self::Referred, self::InformationRequested => 'badge-warning',
            default => 'badge-info',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Draft => 'is-draft',
            self::AwaitingResponse => 'is-sent',
            self::Quoted, self::Accepted => 'is-quoted',
            self::Declined, self::Withdrawn, self::Expired, self::ClosedWithoutResponse => 'is-declined',
            self::Referred, self::InformationRequested, self::ResponseReceived => 'is-review',
        };
    }

    public function isOpen(): bool
    {
        return in_array($this, [self::AwaitingResponse, self::InformationRequested], true);
    }

    /**
     * @return list<string>
     */
    public static function responseValues(): array
    {
        return array_values(array_filter(
            array_map(fn (self $status): string => $status->value, self::cases()),
            fn (string $value): bool => ! in_array($value, [self::Draft->value, self::ClosedWithoutResponse->value, self::ResponseReceived->value], true),
        ));
    }
}
