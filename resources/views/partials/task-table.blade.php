<div class="table-wrap">
    <table>
        <tbody>
        @forelse ($tasks as $task)
            <tr>
                <td><a href="{{ route('tasks.show', $task) }}">{{ $task->title }}</a>
                    <div class="muted">{{ $task->customer?->display_name }} · Due {{ uk_datetime($task->due_at) }}</div>
                </td>
                <td><span class="badge {{ $task->isOverdue() ? 'badge-danger' : '' }}">{{ $task->status->label() }}</span></td>
            </tr>
        @empty
            <tr><td class="empty">Nothing in this list.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
