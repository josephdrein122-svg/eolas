<?php

namespace App\Enums;

enum EmailCategory: string
{
    case Enquiry = 'enquiry';
    case RiskPresentation = 'risk_presentation';
    case Acknowledgement = 'acknowledgement';
    case InformationRequest = 'information_request';
    case Quotation = 'quotation';
    case RevisedQuotation = 'revised_quotation';
    case Referral = 'referral';
    case Decline = 'decline';
    case Expiry = 'expiry';
    case Acceptance = 'acceptance';
    case Placement = 'placement';
    case Unrelated = 'unrelated';

    public function label(): string
    {
        return match ($this) {
            self::Enquiry => 'New quotation enquiry',
            self::RiskPresentation => 'Risk presentation',
            self::Acknowledgement => 'Underwriter acknowledgement',
            self::InformationRequest => 'Additional information request',
            self::Quotation => 'Quotation offered',
            self::RevisedQuotation => 'Revised quotation',
            self::Referral => 'Referral',
            self::Decline => 'Decline',
            self::Expiry => 'Quotation expiry',
            self::Acceptance => 'Acceptance',
            self::Placement => 'Policy placement confirmation',
            self::Unrelated => 'Unrelated correspondence',
        };
    }
}
