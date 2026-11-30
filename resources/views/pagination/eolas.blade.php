<nav class="pager" aria-label="Pagination">
    <p>{{ $paginator->total() }} {{ \Illuminate\Support\Str::plural('record', $paginator->total()) }} · page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }}</p>
    <form method="get">
        @foreach (request()->except(['per_page', 'page']) as $name => $value)
            @if (is_string($value))
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endif
        @endforeach
        <label>Rows
            <select name="per_page" aria-label="Rows per page" onchange="this.form.submit()">
                @foreach ([10, 25, 50] as $size)
                    <option value="{{ $size }}" @selected((int) request('per_page', 10) === $size)>{{ $size }}</option>
                @endforeach
            </select>
        </label>
    </form>
    @if ($paginator->hasPages())
        <p class="pager-links">
            @if ($paginator->onFirstPage())
                <span class="btn" aria-disabled="true">Previous</span>
            @else
                <a class="btn" href="{{ $paginator->previousPageUrl() }}">Previous</a>
            @endif
            @foreach ($paginator->getUrlRange(max(1, $paginator->currentPage() - 2), min($paginator->lastPage(), $paginator->currentPage() + 2)) as $page => $url)
                @if ($page === $paginator->currentPage())
                    <span class="btn is-current" aria-current="page">{{ $page }}</span>
                @else
                    <a class="btn" href="{{ $url }}">{{ $page }}</a>
                @endif
            @endforeach
            @if ($paginator->hasMorePages())
                <a class="btn btn-navy" href="{{ $paginator->nextPageUrl() }}">Next</a>
            @else
                <span class="btn" aria-disabled="true">Next</span>
            @endif
        </p>
    @endif
</nav>
