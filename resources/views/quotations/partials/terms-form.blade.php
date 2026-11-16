<form method="post" action="{{ $action }}">
    @csrf
    @method('PUT')
    <div class="form-grid">
        <div class="field"><label for="deposit_percent">Deposit percent</label><input id="deposit_percent" name="deposit_percent" type="number" min="0" max="100" value="{{ old('deposit_percent', $terms->depositPercent) }}"></div>
        <div class="field"><label for="instalment_count">Number of monthly payments</label><input id="instalment_count" name="instalment_count" type="number" min="1" max="12" value="{{ old('instalment_count', $terms->instalmentCount) }}"></div>
        <div class="field"><label for="fee_percent">Instalment fee percent</label><input id="fee_percent" name="fee_percent" type="number" min="0" max="100" step="0.01" value="{{ old('fee_percent', $terms->feePercent) }}"></div>
        <div class="field"><label for="extra_fee">Extra payment (£)</label><input id="extra_fee" name="extra_fee" type="number" min="0" max="1000" step="0.01" value="{{ old('extra_fee', $terms->extraFee) }}"></div>
    </div>
    <div class="field"><label for="sales_script">Script to read before payment</label><textarea id="sales_script" name="sales_script" rows="5">{{ old('sales_script', $terms->salesScript) }}</textarea></div>
    <div class="field"><label for="direct_debit_script">Direct debit script</label><textarea id="direct_debit_script" name="direct_debit_script" rows="5">{{ old('direct_debit_script', $terms->directDebitScript) }}</textarea></div>
    <button class="btn btn-secondary" type="submit">Save payment terms</button>
</form>
