<div class="field"><label>Insurer name</label><input name="insurer_name" value="{{ $quote?->insurer_name }}" required maxlength="160"></div>
<div class="field"><label>Annual premium, including IPT</label><input name="annual_premium" value="{{ $quote?->annual_premium }}" inputmode="decimal" required></div>
<div class="field"><label>Compulsory excess</label><input name="compulsory_excess" value="{{ $quote?->compulsory_excess }}" inputmode="decimal"></div>
<div class="field"><label>Voluntary excess</label><input name="voluntary_excess" value="{{ $quote?->voluntary_excess }}" inputmode="decimal"></div>
<div class="field"><label>Total excess</label><input name="total_excess" value="{{ $quote?->total_excess }}" inputmode="decimal"></div>
<div class="field"><label>Cover type</label><input name="cover_type" value="{{ $quote?->cover_type }}" maxlength="80"></div>
<div class="field"><label>Quote reference</label><input name="quote_reference" value="{{ $quote?->quote_reference }}" maxlength="80"></div>
<div class="field"><label>Quotation date</label><input type="date" name="quoted_on" value="{{ $quote?->quoted_on?->toDateString() }}"></div>
<div class="field"><label>Valid until</label><input type="date" name="valid_until" value="{{ $quote?->valid_until?->toDateString() }}"></div>
<div class="field"><label>Exclusions or conditions</label><textarea name="exclusions" rows="2">{{ $quote?->exclusions }}</textarea></div>
<div class="field"><label>Notes</label><textarea name="notes" rows="2">{{ $quote?->notes }}</textarea></div>
