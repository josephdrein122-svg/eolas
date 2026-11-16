<section class="card card-pad">
    <h2>Original and revised</h2>
    @if ($comparison['original_version'] === null)
        <p>No quote version is stored yet.</p>
    @elseif ($comparison['original_version'] === $comparison['revised_version'])
        <p>Version {{ $comparison['original_version'] }} is the only version. A re-quote keeps this version and stores the correction as the next one. No insurer is contacted.</p>
    @else
        <p>Version {{ $comparison['original_version'] }} is the original. Version {{ $comparison['revised_version'] }} is the latest revision. Changed answers are marked. No insurer is contacted.</p>
    @endif
    @if ($comparison['rows'] !== [])
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Question</th>
                        <th>Original</th>
                        <th>Revised</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($comparison['rows'] as $row)
                        <tr @class(['is-changed' => $row['changed']])>
                            <th>{{ $row['label'] }}</th>
                            <td>{{ $row['original'] }}</td>
                            <td>{{ $row['revised'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
