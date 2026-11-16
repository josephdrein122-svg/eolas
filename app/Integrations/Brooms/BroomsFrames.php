<?php

namespace App\Integrations\Brooms;

/**
 * Element order taken from the supplied create-brooms documents.
 * GAP and Wedding do not share the same bpy order. No element is added
 * that those documents did not contain.
 */
final class BroomsFrames
{
    /** @var list<string> */
    public const CLIENT = [
        'refno', 'agent', 'name', 'addr1', 'addr2', 'addr3', 'addr4', 'pcode',
        'tel', 'email', 'title', 'forenames', 'dob', 'sex', 'mar',
    ];

    /** @var list<string> */
    public const GAP_POLICY = ['Ptype', 'Brand', 'Idat', 'Insco', 'Cust.Class'];

    /** @var list<string> */
    public const WEDDING_POLICY = ['Ptype', 'Idat', 'Insco', 'UltIns01', 'Brand', 'Cust.Class'];

    /** @var list<string> */
    public const CONSENT = [
        'Dpc.date1', 'Dpc.to1', 'Dpc.type1', 'Mktc.date1', 'Mktc.to1', 'Mktc.type1',
        'Sms.consent', 'Sms.request', 'Email.consent', 'Email.request',
        'Tel.consent', 'Tel.request', 'Post.consent', 'Post.request',
    ];

    /**
     * Wording that is identical in both supplied documents.
     *
     * @var array<string, string>
     */
    public const CONSENT_LABELS = [
        'Dpc.to1' => 'Process All Data',
        'Dpc.type1' => 'Online',
        'Mktc.to1' => 'Marketing via Broker',
        'Mktc.type1' => 'Online',
    ];

    /** @var list<string> */
    public const PAYMENT = ['Paid.amt', 'Paymethod', 'Card.paid', 'Use.pf', 'Settle.charge'];

    /** @var list<string> */
    public const GAP_QUOTE = [
        'Type', 'Reg', 'Makemodel', 'Enginesize', 'Year', 'Fuel', 'Gears', 'Price', 'Price2',
        'Mileage', 'Date', 'Type2', 'Covertype', 'Origin', 'wonderref', 'Firstname', 'Lastname',
        'Payment', 'Address1',
    ];

    /** @var list<string> */
    public const ACCOUNT = [
        'Ac.holder', 'Ac.number', 'Sort.code', 'Ac.title', 'Ac.forenames', 'Ac.surname',
        'Ac.addr1', 'Ac.addr2', 'Ac.addr3', 'Ac.addr4', 'Ac.pcode', 'Ac.holder.dob', 'Ac.mobile',
        'Bank.addr1', 'Bank.addr2', 'Bank.addr3', 'Bank.addr4', 'Bank.pcode', 'Bank.name',
    ];

    /** @var list<string> */
    public const GAP_PREMIUM = [
        'Poltype', 'Covertype', 'Reg', 'Year', 'Purchasedate', 'Purchaseprice', 'Indemnity',
        'Policyterm', 'Net', 'Comm', 'IPT', 'Total', 'Fee', 'Grandtotal', 'Startdate',
        'LPGpolnum', 'Discount',
    ];

    /** @var list<string> */
    public const EARNED = ['Date'];

    /** @var list<string> */
    public const CEREMONY = [
        'Ceremonyname', 'Ceremonypcode', 'Ceremonydate', 'Receptionname', 'Receptionpcode', 'Receptiondate',
        'Part1firstname', 'Part1surname', 'Part1dob', 'Part2firstname', 'Part2surname', 'Part2dob',
        'Gppart1', 'Gppart2', 'Type', 'Where', 'Relationship', 'Country', 'Add1', 'Add2', 'Pcode',
        'Tel3', 'Part1email', 'Tel4', 'Part2email', 'Guest2',
    ];

    /** @var list<string> */
    public const WEDDING_COVER = [
        'Optselect1', 'Optselect2', 'Optselect3', 'Banding', 'Quoteref2', 'Source', 'Liabilitytype', 'Marqdays',
    ];

    /** @var list<string> */
    public const GAP_ORDER = ['bpy', 'GD', 'GAPQ', 'DC', 'BFH', 'GAPP', 'EARN'];

    /** @var list<string> */
    public const WEDDING_ORDER = ['bpy', 'GD', 'WEDI', 'WEDD', 'DC'];

    /**
     * @param  array<string, mixed>  $supplied
     * @return array<string, mixed>
     */
    public static function consent(array $supplied): array
    {
        foreach (self::CONSENT_LABELS as $name => $label) {
            if (! isset($supplied[$name]) || $supplied[$name] === '') {
                $supplied[$name] = $label;
            }
        }

        return $supplied;
    }
}
