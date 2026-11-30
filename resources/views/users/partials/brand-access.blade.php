<fieldset class="field brand-access">
    <legend>Brand access</legend>
    <p class="hint">Choose every brand this person can work in.</p>
    <div class="brand-access-grid">
        @foreach ($brands as $brand)
            <label class="brand-access-card">
                <span class="brand-access-mark" style="--brand-mark: {{ $brand->sidebar_colour ?: '#15252b' }}"></span>
                <span>
                    <strong>{{ $brand->name }}</strong>
                    <small>{{ $brand->code }}</small>
                </span>
                <input type="checkbox" name="brand_ids[]" value="{{ $brand->id }}" @checked(in_array($brand->id, old('brand_ids', []), true))>
            </label>
        @endforeach
    </div>
</fieldset>
