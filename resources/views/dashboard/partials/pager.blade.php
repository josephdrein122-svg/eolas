@if ($records->total() > 5)
    <nav class="home-pager" aria-label="{{ $label }}">
        <p>Showing {{ $records->firstItem() }}–{{ $records->lastItem() }} of {{ $records->total() }}</p>
        <p>
            @if ($records->onFirstPage())
                <span>Previous</span>
            @else
                <a href="{{ $records->previousPageUrl() }}">Previous</a>
            @endif
            @foreach ($records->getUrlRange(max(1, $records->currentPage() - 2), min($records->lastPage(), $records->currentPage() + 2)) as $page => $url)
                @if ($page === $records->currentPage())
                    <span aria-current="page">{{ $page }}</span>
                @else
                    <a href="{{ $url }}">{{ $page }}</a>
                @endif
            @endforeach
            @if ($records->hasMorePages())
                <a href="{{ $records->nextPageUrl() }}">Next</a>
            @else
                <span>Next</span>
            @endif
        </p>
    </nav>
@endif
