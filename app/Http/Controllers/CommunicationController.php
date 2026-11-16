<?php

namespace App\Http\Controllers;

use App\Communications\EmailProvider;
use App\Communications\SmsProvider;
use App\Communications\TelephonyProvider;
use App\Models\CommunicationTemplate;
use App\Models\Conversation;
use App\Support\PageSize;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;

class CommunicationController extends Controller
{
    public function index(EmailProvider $email, SmsProvider $sms, TelephonyProvider $telephony): View
    {
        abort_unless(auth()->user()->hasPermission('communications.view'), 403);

        return view('communications.index', [
            'conversations' => Conversation::query()->with('customer')->latest()->paginate(PageSize::from(request()))->withQueryString(),
            'templates' => CommunicationTemplate::query()
                ->where(function ($query): void {
                    $query->whereNull('brand_id')->orWhere('brand_id', Context::get('brand_id'));
                })
                ->latest()
                ->limit(20)
                ->get(),
            'providers' => [
                'email' => 'Email delivery is not connected.',
                'sms' => 'SMS delivery is not connected.',
                'phone' => 'Telephony is not connected.',
            ],
            'emailProvider' => $email::class,
            'smsProvider' => $sms::class,
            'telephonyProvider' => $telephony::class,
        ]);
    }
}
