@extends('wrapped::layout')

@section('title', 'Laravel Wrapped: not allowed')

@section('content')
<main class="notice">
    <h1>Laravel Wrapped is not open here</h1>
    <p>The story shows your team's year, so it opens only in the <code>local</code> environment.
        This app runs in <code>{{ $environment }}</code>.</p>
    <p>To open it here, define who may see it in a service provider, for example in <code>AppServiceProvider::boot()</code>:</p>
    <pre><code>use Illuminate\Support\Facades\Gate;

Gate::define('viewWrapped', fn ($user) => in_array($user?->email, [
    'you@example.com',
]));</code></pre>
    <p>Or read it in the terminal: <code>php artisan wrapped</code></p>
</main>
@endsection
