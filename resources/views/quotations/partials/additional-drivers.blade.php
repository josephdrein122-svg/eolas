@php
    $driverChoice = old('additional_driver_choice', $profile->additionalDriverChoice ?? '');

    if ($driverChoice === '' && $profile->additionalDrivers !== []) {
        $driverChoice = 'yes';
    }
@endphp
<h2>Additional drivers</h2>
<p class="hint">Add another driver only when someone else will be named on the policy.</p>
<fieldset class="segmented">
    <legend id="label_additional_driver_choice">Do you want to add an additional driver?</legend>
    <label class="ask-choice"><input type="radio" name="additional_driver_choice" value="yes" @checked($driverChoice === 'yes')> Yes</label>
    <label class="ask-choice"><input type="radio" name="additional_driver_choice" value="no" @checked($driverChoice === 'no')> No</label>
</fieldset>
<div data-show-when-fields="additional_driver_choice" data-show-when-values="yes" @if ($driverChoice !== 'yes') hidden @endif>
    <p>Add each driver separately. Four additional drivers can be saved. The proposer is counted as well.</p>
    @for ($slot = 0; $slot < 4; $slot++)
        @php
            $driver = $profile->additionalDrivers[$slot] ?? ['first_name' => '', 'surname' => '', 'name' => '', 'date_of_birth' => ''];
            $hasDriver = trim((string) ($driver['first_name'] ?? '')) !== '' || trim((string) ($driver['surname'] ?? '')) !== '' || trim((string) ($driver['name'] ?? '')) !== '' || trim((string) ($driver['date_of_birth'] ?? '')) !== '';
        @endphp
        <article class="card card-pad driver-card" data-driver-slot @if ($slot > 0 && ! $hasDriver && old('drivers.'.$slot.'.first_name') === null && old('drivers.'.$slot.'.name') === null) hidden @endif>
            <header class="driver-card-head">
                <h3>Additional driver {{ $slot + 1 }}</h3>
                <button class="btn" type="button" data-remove-driver>Remove driver</button>
            </header>
            @if (trim((string) ($driver['name'] ?? '')) !== '' && trim((string) ($driver['first_name'] ?? '')) === '' && trim((string) ($driver['surname'] ?? '')) === '')
                <p>A combined name is already saved. Enter the first name and surname separately. The combined name stays until those names are saved.</p>
                <input type="hidden" name="drivers[{{ $slot }}][name]" value="{{ old('drivers.'.$slot.'.name', $driver['name']) }}">
            @endif
            <div class="form-grid">
                <div class="field">
                    <label for="driver_first_{{ $slot }}">First name</label>
                    <input id="driver_first_{{ $slot }}" name="drivers[{{ $slot }}][first_name]" value="{{ old('drivers.'.$slot.'.first_name', $driver['first_name'] ?? '') }}" maxlength="40">
                    <span class="field-tick" data-field-tick hidden><svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="8"/><path d="M4.2 8.2 6.7 10.6 11.6 5.6" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                </div>
                <div class="field">
                    <label for="driver_surname_{{ $slot }}">Surname</label>
                    <input id="driver_surname_{{ $slot }}" name="drivers[{{ $slot }}][surname]" value="{{ old('drivers.'.$slot.'.surname', $driver['surname'] ?? '') }}" maxlength="40">
                    <span class="field-tick" data-field-tick hidden><svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="8"/><path d="M4.2 8.2 6.7 10.6 11.6 5.6" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                </div>
                <div class="field">
                    <label for="driver_dob_{{ $slot }}">Date of birth</label>
                    <input id="driver_dob_{{ $slot }}" type="date" name="drivers[{{ $slot }}][date_of_birth]" value="{{ old('drivers.'.$slot.'.date_of_birth', $driver['date_of_birth'] ?? '') }}">
                    <span class="field-tick" data-field-tick hidden><svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="8"/><path d="M4.2 8.2 6.7 10.6 11.6 5.6" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                </div>
            </div>
        </article>
    @endfor
    <button class="btn" type="button" data-add-driver>Add another driver</button>
</div>
<div data-show-when-fields="additional_driver_choice" data-show-when-values="no" @if ($driverChoice !== 'no' || $profile->additionalDrivers === []) hidden @endif>
    @if ($profile->additionalDrivers !== [])
        <p>Saved additional drivers stay on the quotation and are not sent while this answer is No.</p>
        <label class="ask-choice"><input type="checkbox" name="remove_additional_drivers" value="1" @checked(old('remove_additional_drivers'))> Remove the saved additional drivers</label>
    @endif
</div>
