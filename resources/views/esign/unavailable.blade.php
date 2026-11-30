@extends('layouts.quote')
@section('content')
    <h1>This signing link is not available</h1>
    @if (($reason ?? '') === 'superseded')
        <p>This document pack has been replaced. Ask your adviser for the latest signing link. Nothing has been signed.</p>
    @else
        <p>The link may have expired, been revoked, or already been used. Ask your adviser for a new link. Nothing has been signed.</p>
    @endif
@endsection
