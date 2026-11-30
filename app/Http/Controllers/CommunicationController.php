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
        $channel = request()->string('channel')->toString();
        $counts = Conversation::query()->selectRaw(
            "count(*) as total, sum(channel = 'email') as email, sum(channel = 'phone') as phone, sum(channel = 'sms') as sms",
        )->first();

        return view('communications.index', [
            'channel' => in_array($channel, ['email', 'phone', 'sms'], true) ? $channel : '',
            'counts' => [
                'total' => (int) ($counts->total ?? 0),
                'email' => (int) ($counts->email ?? 0),
                'phone' => (int) ($counts->phone ?? 0),
                'sms' => (int) ($counts->sms ?? 0),
            ],
            'conversations' => Conversation::query()->with('customer')->latest()
                ->when($channel === 'email', fn ($query) => $query->where('channel', 'email'))
                ->when($channel === 'phone', fn ($query) => $query->where('channel', 'phone'))
                ->when($channel === 'sms', fn ($query) => $query->where('channel', 'sms'))
                ->paginate(PageSize::from(request()))
                ->withQueryString(),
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
