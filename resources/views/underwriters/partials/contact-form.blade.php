@php
    $current = $contact ?? null;
@endphp
<form method="post" action="{{ $action }}">
    @csrf
    @if ($current)
        @method('PUT')
    @endif
    <input type="hidden" name="form" value="{{ $formKey }}">
    <input type="hidden" name="return_tab" value="{{ $returnTab ?? $tab }}">
    <input type="hidden" name="return_q" value="{{ $filters['search'] }}">
    <input type="hidden" name="return_kind" value="{{ $filters['kind'] }}">
    <input type="hidden" name="return_insurer" value="{{ $filters['insurer'] }}">
    <input type="hidden" name="return_product" value="{{ $filters['product'] }}">
    <input type="hidden" name="return_status" value="{{ $filters['status'] }}">
    <input type="hidden" name="return_per_page" value="{{ request('per_page') }}">
    <header class="drawer-head">
        <h2>{{ $title }}</h2>
        <button class="btn" type="button" data-close>Close</button>
    </header>
    <div class="drawer-body">
        <div class="uw-fields">
            <div class="field is-wide"><label for="contact-name-{{ $formKey }}">Contact name</label><input id="contact-name-{{ $formKey }}" name="name" value="{{ old('form') === $formKey ? old('name') : $current?->name }}" required maxlength="120"></div>
            <div class="field"><label for="contact-email-{{ $formKey }}">Email</label><input id="contact-email-{{ $formKey }}" name="email" type="email" value="{{ old('form') === $formKey ? old('email') : $current?->email }}" required maxlength="160"></div>
            <div class="field"><label for="contact-phone-{{ $formKey }}">Telephone</label><input id="contact-phone-{{ $formKey }}" name="telephone" value="{{ old('form') === $formKey ? old('telephone') : $current?->telephone }}" maxlength="40"></div>
            <div class="field is-wide"><label for="contact-source-{{ $formKey }}">Source of information</label><input id="contact-source-{{ $formKey }}" name="information_source" value="{{ old('form') === $formKey ? old('information_source') : $current?->information_source }}" required maxlength="500"></div>
            <div class="field"><label for="contact-confirmed-{{ $formKey }}">Last confirmed</label><input id="contact-confirmed-{{ $formKey }}" name="information_confirmed_on" type="date" value="{{ old('form') === $formKey ? old('information_confirmed_on') : $current?->information_confirmed_on?->toDateString() }}"></div>
            <div class="field"><label for="contact-status-{{ $formKey }}">Status</label>
                <select id="contact-status-{{ $formKey }}" name="status" required>
                    <option value="active" @selected((old('form') === $formKey ? old('status') : $current?->status?->value ?? 'active') === 'active')>Active</option>
                    <option value="inactive" @selected((old('form') === $formKey ? old('status') : $current?->status?->value) === 'inactive')>Inactive</option>
                </select>
            </div>
        </div>
        <p class="hint">A recorded contact is not confirmation of submission authority. No email is sent.</p>
        @if ($errors->any() && old('form') === $formKey)
            <div class="banner">{{ $errors->first() }}</div>
        @endif
    </div>
    <footer class="drawer-foot">
        <button class="btn" type="button" data-close>Cancel</button>
        <button class="btn btn-navy" type="submit">{{ $submit }}</button>
    </footer>
</form>
