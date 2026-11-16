@php
    $rows = [];

    foreach ($results as $index => $result) {
        if (! is_array($result)) {
            continue;
        }

        $amount = $result['premium'] ?? null;
        $rows[] = [
            'index' => $index,
            'result' => $result,
            'priced' => ($result['status'] ?? '') === 'quoted' && is_numeric($amount) && (float) $amount > 0,
        ];
    }

    usort($rows, function (array $left, array $right): int {
        if ($left['priced'] !== $right['priced']) {
            return $left['priced'] ? -1 : 1;
        }

        if ($left['priced'] && $right['priced']) {
            return ((float) $left['result']['premium']) <=> ((float) $right['result']['premium']);
        }

        return $left['index'] <=> $right['index'];
    });

    $addons = array_values(array_filter($addons ?? [], 'is_array'));
@endphp
@if ($rows === [])
    <p class="muted">No insurer results stored yet.</p>
@else
    <ul class="result-list">
        @foreach ($rows as $row)
            @php
                $result = $row['result'];
                $extra = is_array($result['extra'] ?? null) ? $result['extra'] : [];
                $reason = $extra['StatusMessage'] ?? ($result['note'] ?? null);
                $reason = is_string($reason) && trim($reason) !== '' ? trim($reason) : null;
                $detailId = 'result-detail-'.$row['index'];
                $lines = [];

                if (! empty($result['voluntary_excess'])) {
                    $lines[] = ['Voluntary XS', money((string) $result['voluntary_excess'])];
                }

                if (! empty($result['policy_excess'])) {
                    $lines[] = ['Policy XS', money((string) $result['policy_excess'])];
                }

                if (! empty($result['scheme'])) {
                    $lines[] = ['Cover', (string) $result['scheme']];
                }

                $lines[] = ['Exclusions', $reason ?? ($row['priced'] ? 'None returned with this price.' : 'None returned.')];

                foreach ([
                    'PremiumLessIPT' => 'Premium excluding IPT',
                    'IPT' => 'IPT',
                    'Fee' => 'Fee',
                    'PremiumInclFee' => 'Premium including fee',
                ] as $key => $label) {
                    $value = $extra[$key] ?? null;

                    if (is_numeric($value)) {
                        $lines[] = [$label, money((string) $value)];
                    }
                }

                if (isset($extra['IPTRate']) && is_scalar($extra['IPTRate']) && trim((string) $extra['IPTRate']) !== '') {
                    $lines[] = ['IPT rate', trim((string) $extra['IPTRate'])];
                }

                foreach (['InceptDateTime' => 'Cover starts', 'ExpiryDateTime' => 'Cover ends'] as $key => $label) {
                    $value = $extra[$key] ?? null;

                    if (! is_scalar($value) || trim((string) $value) === '') {
                        continue;
                    }

                    try {
                        $lines[] = [$label, uk_datetime($value)];
                    } catch (\Throwable) {
                        $lines[] = [$label, trim((string) $value)];
                    }
                }
            @endphp
            <li>
                <div class="result-line">
                    <span>{{ $result['insurer'] ?? 'Insurer' }}</span>
                    <span class="result-end">
                        @if ($row['priced'])
                            <strong>{{ money((string) $result['premium']) }}</strong>
                        @else
                            <span class="result-status">{{ ucfirst((string) ($result['status'] ?? 'Result')) }}</span>
                        @endif
                        <button class="result-toggle" type="button" aria-expanded="false" aria-controls="{{ $detailId }}" data-result-toggle>
                            <span class="sr-only">Show the detail</span>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                        </button>
                    </span>
                </div>
                <div class="result-detail" id="{{ $detailId }}" hidden>
                    <dl>
                        @foreach ($lines as [$label, $value])
                            <div>
                                <dt>{{ $label }}</dt>
                                <dd>{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                    @if ($addons !== [])
                        <h3>Optional cover</h3>
                        <ul>
                            @foreach ($addons as $addon)
                                <li>
                                    <strong>{{ $addon['name'] ?? 'Cover' }}</strong>
                                    {{ ! empty($addon['included']) ? 'Included' : 'Not included' }}
                                    @if (! empty($addon['premium']))
                                        {{ money((string) $addon['premium']) }}
                                    @endif
                                    @if (! empty($addon['description']))
                                        <span>{{ $addon['description'] }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </li>
        @endforeach
    </ul>
@endif
