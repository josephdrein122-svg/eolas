<div class="table-wrap"><table><tbody>
    @forelse ($policies as $policy)
        <tr>
            <td>{{ $policy->product?->name }}</td>
            <td>{{ $policy->insurer?->name ?: 'Not recorded' }}</td>
            <td><a href="{{ route('policies.show', $policy) }}">{{ $policy->policy_number }}</a></td>
            <td>{{ uk_date($policy->inception_date) }}</td>
            <td>{{ uk_date($policy->expiry_date) }}</td>
            <td>{{ $policy->status->label() }}</td>
        </tr>
    @empty
        <tr><td class="empty">{{ $empty }}</td></tr>
    @endforelse
</tbody></table></div>
