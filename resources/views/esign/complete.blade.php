@extends('layouts.quote')
@section('content')
    <div class="accept-page">
        @if (! empty($stopped))
            <h1>Signing has stopped <x-info-tip>Nothing was signed. An adviser needs to prepare a new document pack.</x-info-tip></h1>
            <p>Nothing was signed. An adviser needs to review {{ $pack->reference }} before a new document pack can be prepared.</p>
        @else
            <h1>Thank You — Your Proposal Has Been Accepted <x-info-tip>Your signed documents have been received. Cover starts when the policy is confirmed.</x-info-tip></h1>
            <p>Your signed documents have been received by All Sport Insurance.</p>
            <p>Our team will review your acceptance and arrange the next steps.</p>
            <p>Your insurance cover is not active until we have confirmed that your policy has been arranged.</p>
            @if (! empty($download))
                <p><a class="btn btn-primary" href="{{ $download }}">Download signed acceptance</a></p>
            @endif
        @endif
    </div>
@endsection
