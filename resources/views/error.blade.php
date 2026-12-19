@extends('wrapped::layout')

@section('title', 'Laravel Wrapped')

@section('content')
<main class="notice">
    <h1>Laravel Wrapped cannot show this</h1>
    <p>{{ $message }}</p>
    <p><a href="{{ route('wrapped.page') }}">Show this year</a></p>
</main>
@endsection
