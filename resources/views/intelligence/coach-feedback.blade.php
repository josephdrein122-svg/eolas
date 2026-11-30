@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>Sales coach feedback <x-info-tip>Feedback records the product, objection category, model and time. It does not change the model.</x-info-tip></h1>
            <p>Feedback for {{ $brand?->name ?? 'this broker' }} only. It records the product, objection category, model and time. It does not store the customer, the objection, or the draft, and it does not change the model.</p>
        </div>
    </header>
    <section class="stat-grid">
        <article class="card card-pad"><h2>{{ $helpful }}</h2><p>Helpful</p></article>
        <article class="card card-pad"><h2>{{ $unhelpful }}</h2><p>Not helpful</p></article>
    </section>
    <section class="card">
        <table>
            <thead><tr><th>When</th><th>Product</th><th>Objection</th><th>Model</th><th>Helpful</th><th>Note</th></tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td>{{ uk_datetime($row->created_at) }}</td>
                        <td>{{ $row->product_name }}</td>
                        <td>{{ \App\Services\Ai\ObjectionCategory::label($row->objection_category) }}</td>
                        <td>{{ $row->model }}</td>
                        <td>{{ $row->helpful ? 'Yes' : 'No' }}</td>
                        <td>{{ $row->note ?: 'None' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6">No feedback has been recorded for this broker.</td></tr>
                @endforelse
            </tbody>
        </table>
        {{ $rows->links() }}
    </section>
@endsection
