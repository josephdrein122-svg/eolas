@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Pricing Studio</h1><p>Schemes are listed for reference. Live rating is not connected.</p></div></header>
    <div class="banner">No price has been calculated by an external rating engine.</div>
    <section class="card"><div class="table-wrap"><table>
        <thead><tr><th>Scheme</th><th>Product</th><th>Insurer</th><th>Status</th></tr></thead>
        <tbody>@foreach ($schemes as $scheme)<tr><td>{{ $scheme->name }}</td><td>{{ $scheme->product->name }}</td><td>{{ $scheme->insurer->name }}</td><td>{{ $scheme->status->label() }}</td></tr>@endforeach</tbody>
    </table></div></section>
@endsection
