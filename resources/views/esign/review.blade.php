@extends('layouts.quote')
@section('content')
    <style>.sign-pad { width: 100%; height: 220px; touch-action: none; display: block; } @media (min-width: 768px) { .sign-pad { height: 280px; } }</style>
    <div class="accept-page">
        <header class="accept-intro">
            <h1>Review and Accept Your Insurance Proposal <x-info-tip>Signing records your acceptance of this proposal. Cover starts when the policy is issued.</x-info-tip></h1>
            <p>Welcome {{ $review['first_name'] !== '' ? $review['first_name'] : 'there' }}.</p>
            <p>Please review the saved documents for this proposal before you sign. These are the documents prepared for this pack version.</p>
        </header>

        <section class="accept-summary" aria-label="Proposal summary">
            <p><span>Quotation</span><strong>{{ $review['quotation_reference'] }}</strong></p>
            @if (($review['quotation_acceptance'] ?? false) === true)
                <p><span>Insurer</span><strong>{{ $review['insurer'] !== '' ? $review['insurer'] : 'Not recorded' }}</strong></p>
                @if (($review['selected_premium'] ?? '') !== '')
                    <p><span>Insurer premium</span><strong>GBP {{ $review['selected_premium'] }}</strong></p>
                @endif
                <p><span>Premium offered to you</span><strong>{{ $review['premium'] !== '' ? $review['premium'] : 'Not recorded' }}</strong></p>
                <p>Signing accepts this quotation and asks All Sport Insurance to proceed. It does not put cover in force.</p>
            @else
                @if ($review['confirmed'] && $review['insurer'] !== '')
                    <p><span>Insurer</span><strong>{{ $review['insurer'] }}</strong></p>
                @endif
                @if ($review['confirmed'] && $review['premium'] !== '')
                    <p><span>Agreed premium</span><strong>{{ $review['premium'] }}</strong></p>
                @endif
                @if (! $review['confirmed'])
                    <p>Insurer and premium are not confirmed.</p>
                @endif
            @endif
            <p>Your insurance cover has not started.</p>
        </section>

        <form method="post" action="{{ route('esign.sign', ['token' => $token]) }}" id="signature-form">
            @csrf
            <section class="accept-docs" aria-label="Documents to review">
                @foreach ($review['cards'] as $card)
                    <article class="accept-doc">
                        <h2>{{ $card['title'] }}</h2>
                        @if ($card['note'] !== '')
                            <p>{{ $card['note'] }}</p>
                        @endif
                        <div class="accept-actions">
                            <a class="btn" href="{{ $card['view'] }}" target="_blank" rel="noopener">View PDF</a>
                            <a class="btn" href="{{ $card['download'] }}">Download PDF</a>
                        </div>
                        @if ($card['kind'] === 'proposal')
                            <label class="check-row"><input type="checkbox" name="reviewed_proposal" value="1" data-sign-ready> I have reviewed this document.</label>
                        @elseif ($card['kind'] === 'statement')
                            <label class="check-row"><input type="checkbox" name="reviewed_statement" value="1" data-sign-ready> I have reviewed this document.</label>
                        @elseif ($loop->last)
                            <label class="check-row"><input type="checkbox" name="reviewed_ipid" value="1" data-sign-ready> I have reviewed this document.</label>
                        @endif
                    </article>
                @endforeach
            </section>

            <section class="accept-doc" id="declaration">
                <h2>Declaration</h2>
                @foreach (preg_split("/\n{2,}/", (string) ($review['declaration'] ?? '')) ?: [] as $paragraph)
                    @if (trim((string) $paragraph) !== '')
                        <p>{{ $paragraph }}</p>
                    @endif
                @endforeach
                <label class="check-row"><input type="checkbox" name="declaration_accepted" value="1" data-sign-ready> @if (($review['quotation_acceptance'] ?? false) === true) I have reviewed the quotation and documents and would like All Sport Insurance to proceed. I understand that signing does not put cover in force. @else I have reviewed the documents, confirm my details are correct and authorise All Sport Insurance to proceed. @endif</label>
            </section>

            <section class="accept-doc" id="signature">
                <h2>Your Signature</h2>
                <p>Please sign in the box below.</p>
                @if ($errors->any())
                    <p>{{ $errors->first() }}</p>
                @endif
                <label>Full name
                    <input name="signatory_name" value="{{ old('signatory_name') }}" required maxlength="120" autocomplete="name" data-sign-ready>
                </label>
                <canvas id="signature-pad" class="sign-pad" width="600" height="220" aria-label="Signature drawing area"></canvas>
                <input type="hidden" name="signature" id="signature-image">
                <div class="accept-actions">
                    <button class="btn" type="button" id="signature-clear">Clear Signature</button>
                    <button class="btn btn-primary" type="submit" id="signature-submit" disabled>Sign &amp; Accept Proposal</button>
                </div>
            </section>
        </form>

        <form method="post" action="{{ route('esign.correction', ['token' => $token]) }}">
            @csrf
            <input type="hidden" name="reason" value="details_incorrect">
            <button class="btn" type="submit">My Details Are Incorrect</button>
        </form>
        <form method="post" action="{{ route('esign.correction', ['token' => $token]) }}">
            @csrf
            <input type="hidden" name="reason" value="assisted_signature">
            <p>If you cannot draw a signature, ask an adviser to arrange another way. This does not record a signature.</p>
            <button class="btn" type="submit">I cannot draw a signature</button>
        </form>
    </div>
    <script>
        (function () {
            const canvas = document.getElementById('signature-pad');
            const form = document.getElementById('signature-form');
            const clear = document.getElementById('signature-clear');
            const submit = document.getElementById('signature-submit');
            const image = document.getElementById('signature-image');
            if (!canvas || !form || !canvas.getContext) {
                return;
            }
            const context = canvas.getContext('2d');
            let strokes = [];
            let active = null;
            const resize = function () {
                const rect = canvas.getBoundingClientRect();
                const ratio = window.devicePixelRatio || 1;
                canvas.width = Math.max(1, Math.round(rect.width * ratio));
                canvas.height = Math.max(1, Math.round(rect.height * ratio));
                context.setTransform(ratio, 0, 0, ratio, 0, 0);
                context.lineWidth = 2.5;
                context.lineCap = 'round';
                context.lineJoin = 'round';
                context.strokeStyle = '#142126';
                strokes.forEach(function (stroke) {
                    context.beginPath();
                    stroke.forEach(function (point, index) {
                        if (index === 0) {
                            context.moveTo(point.x, point.y);
                        } else {
                            context.lineTo(point.x, point.y);
                        }
                    });
                    context.stroke();
                });
            };
            const point = function (event) {
                const rect = canvas.getBoundingClientRect();
                return { x: event.clientX - rect.left, y: event.clientY - rect.top };
            };
            const ready = function () {
                const boxes = form.querySelectorAll('[data-sign-ready]');
                let complete = strokes.some(function (stroke) { return stroke.length > 1; });
                boxes.forEach(function (field) {
                    if (field.type === 'checkbox') {
                        complete = complete && field.checked;
                    } else {
                        complete = complete && field.value.trim().length > 1;
                    }
                });
                submit.disabled = !complete;
            };
            canvas.addEventListener('pointerdown', function (event) {
                canvas.setPointerCapture(event.pointerId);
                active = [];
                strokes.push(active);
                active.push(point(event));
                event.preventDefault();
            });
            canvas.addEventListener('pointermove', function (event) {
                if (!active) {
                    return;
                }
                active.push(point(event));
                const from = active[active.length - 2];
                const to = active[active.length - 1];
                context.beginPath();
                context.moveTo(from.x, from.y);
                context.lineTo(to.x, to.y);
                context.stroke();
                event.preventDefault();
            });
            const finish = function () {
                active = null;
                ready();
            };
            canvas.addEventListener('pointerup', finish);
            canvas.addEventListener('pointercancel', finish);
            clear.addEventListener('click', function () {
                strokes = [];
                resize();
                image.value = '';
                ready();
            });
            form.querySelectorAll('[data-sign-ready]').forEach(function (field) {
                field.addEventListener('input', ready);
                field.addEventListener('change', ready);
            });
            form.addEventListener('submit', function () {
                image.value = strokes.length ? canvas.toDataURL('image/png') : '';
            });
            window.addEventListener('resize', resize);
            resize();
            ready();
        }());
    </script>
@endsection
