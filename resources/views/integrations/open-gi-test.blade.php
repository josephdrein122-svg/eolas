
@extends('layouts.app')

@section('content')
<div class="integration-desk">
<p class="crumb"><a href="{{ route('integrations.index') }}">Integrations</a> › {{ $currentBrand?->name ?? 'This broker' }} › Historical lookup</p>
<header class="page-header">
    <div>
        <h1>Open GI — XML Export Tester</h1>
        <p>
            Test prospect retrieval through OpenInterchange.
            Lookup branch {{ $lookupBranch }}. Send to Broker stays on branch {{ $prospectBranch }}.
        </p>
    </div>

    <span class="status-pill is-muted">
        Branch {{ $lookupBranch }} · Test
    </span>
</header>

<section class="card card-pad">

    <h2>Export an existing prospect</h2>

    <p class="hint">
        Uses the documented export-apm calculation
        to select a prospect and return its
        customer, policy and risk information,
        provided the calculation is installed.
    </p>

    <form
        method="POST"
        action="{{ route('open-gi-test.export') }}"
    >
        @csrf

        <div
            style="
                display:grid;
                grid-template-columns:repeat(2,minmax(0,1fr));
                gap:16px;
                margin-top:20px;
            "
        >
            <div class="form-group">
                <label for="broker_ref">
                    Prospect reference
                </label>

                <input
                    type="text"
                    id="broker_ref"
                    name="broker_ref"
                    class="form-control"
                    value="{{ old('broker_ref', $broker_ref) }}"
                    placeholder="TEAX001"
                    required
                >
            </div>

            <div class="form-group">
                <label for="policy_ref">
                    Prospect policy reference
                </label>

                <input
                    type="text"
                    id="policy_ref"
                    name="policy_ref"
                    class="form-control"
                    value="{{ old('policy_ref', $policy_ref) }}"
                    placeholder="TEAX001PC1"
                    required
                >
            </div>
        </div>

        <div class="form-group" style="margin-top:16px;">
            <label>Open GI calculation</label>

            <input
                type="text"
                class="form-control"
                value="export-apm"
                readonly
            >

            <p class="hint">
                This is the calculation name from the
                Open GI xStream example documentation.
                It must exist in your installation.
            </p>
        </div>

        <div style="margin-top:18px;">
            <label style="display:flex;gap:10px;align-items:center;">
                <input
                    type="checkbox"
                    name="confirm_send"
                    value="1"
                >
                I understand this contacts the Open GI
                test branch and may consume an xStream
                read unit.
            </label>
        </div>

        @if ($errors->any())
            <div class="card card-pad" style="margin-top:16px;">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <div
            style="
                display:flex;
                gap:10px;
                flex-wrap:wrap;
                margin-top:20px;
            "
        >
            <button
                type="submit"
                class="btn btn-secondary"
                name="intent"
                value="preview"
            >
                Preview XML
            </button>

            <button
                type="submit"
                class="btn"
                name="intent"
                value="send"
                @disabled(!$exportEnabled)
            >
                Run Open GI Export
            </button>
        </div>

        @unless ($exportEnabled)
            <p class="hint" style="margin-top:12px;">
                Live export testing is disabled until
                the export calculation and SOAP
                configuration are verified.
            </p>
        @endunless
    </form>
</section>

@if ($lookupError)
    <section class="card card-pad">
        <h2>Export error</h2>
        <p>{{ $lookupError }}</p>
    </section>
@endif

@if ($request_xml)
    <section class="card card-pad">
        <h2>Generated XML</h2>

        <p class="hint">
            This is the application XML that would
            be submitted to OpenInterchange.
        </p>

        <pre style="
            overflow:auto;
            padding:18px;
            background:#f4f7f8;
            border-radius:12px;
            font-size:12px;
            line-height:1.6;
        ">{{ $request_xml }}</pre>
    </section>
@endif

@if ($result)
    <section class="card card-pad">
        <h2>Open GI response</h2>

        <dl class="policy-facts">
            <div>
                <dt>SOAP call made</dt>
                <dd>{{ $result['called'] ? 'Yes' : 'No' }}</dd>
            </div>

            <div>
                <dt>Branch</dt>
                <dd>{{ $result['branch'] }}</dd>
            </div>

            <div>
                <dt>Action</dt>
                <dd>{{ $result['action'] }}</dd>
            </div>
        </dl>

        <h3 style="margin-top:20px;">
            Raw application response
        </h3>

        <pre style="
            overflow:auto;
            padding:18px;
            background:#f4f7f8;
            border-radius:12px;
            font-size:12px;
            line-height:1.6;
        ">{{ is_string($result['response'])
            ? $result['response']
            : json_encode(
                $result['response'],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            ) }}</pre>

        <p class="hint">
            The response may contain customer data.
            This page is restricted to authorised administrators.
        </p>
    </section>
@endif

<section class="card card-pad">
    <h2>Available xStream export commands</h2>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Command</th>
                    <th>Purpose</th>
                    <th>Test status</th>
                </tr>
            </thead>

            <tbody>
                <tr>
                    <td>XMLSELECT P.CM</td>
                    <td>Select existing prospect</td>
                    <td>Used by export-apm example</td>
                </tr>

                <tr>
                    <td>XMLEXPORTDATA P.CM</td>
                    <td>Export prospect details</td>
                    <td>Used by export-apm example</td>
                </tr>

                <tr>
                    <td>XMLEXPORTDATA P.PY</td>
                    <td>Export prospect policy</td>
                    <td>Used by export-apm example</td>
                </tr>

                <tr>
                    <td>XMLEXPORTDATA APMRISK</td>
                    <td>Export risk details</td>
                    <td>Used by export-apm example</td>
                </tr>

                <tr>
                    <td>XMLSELECT BCM</td>
                    <td>Select Core client</td>
                    <td>Not enabled</td>
                </tr>

                <tr>
                    <td>XMLSELECT BPY</td>
                    <td>Select Core policy</td>
                    <td>Not enabled</td>
                </tr>

                <tr>
                    <td>export-brooms</td>
                    <td>Example Core export calculation</td>
                    <td>Not enabled</td>
                </tr>
            </tbody>
        </table>
    </div>
</section>
</div>
@endsection
