@extends('wrapped::layout')

@section('title', ($project ?? 'Our Laravel app') . ' · ' . $period->label() . ' Wrapped')

@section('content')
<script type="application/json" id="wrapped-data">@json($client)</script>

<header class="bar">
    <div class="bar__title">
        <strong>Laravel Wrapped</strong>
        <span>{{ $project ?? 'Our Laravel app' }} · {{ $period->label() }}</span>
    </div>
    <div class="bar__actions">
        @if ($story !== null)
            <select class="select" data-card-format aria-label="Card size">
                @foreach (\Jtargosz\Wrapped\Cards\CardFormat::cases() as $format)
                    <option value="{{ $format->value }}">{{ $format->label() }}</option>
                @endforeach
            </select>
            <button type="button" class="button" data-action="copy-summary">Copy summary</button>
        @endif
        <button type="button" class="button" data-action="list">List view</button>
        <button type="button" class="button" data-action="privacy" aria-expanded="false" aria-controls="privacy">Privacy</button>
    </div>
</header>

<p class="status" role="status" aria-live="polite" data-status hidden></p>

@if ($story !== null)
    <section class="panel" data-summary-panel hidden>
        <h2>Summary</h2>
        <p>This browser does not allow copying here; select the text and copy it.</p>
        <textarea class="summary" rows="4" readonly data-summary-text aria-label="Summary to share">{{ $summary }}</textarea>
    </section>
@endif

<section id="privacy" class="panel" hidden>
    <h2>Hide before you share</h2>
    <p>These only take things out. Private slides never appear on cards.</p>
    @foreach (['name' => 'Project name', 'people' => 'People', 'files' => 'File names', 'numbers' => 'Exact numbers'] as $flag => $label)
        <label class="toggle">
            <input type="checkbox" data-hide-flag="{{ $flag }}" @checked(in_array($flag, $hide, true))>
            {{ $label }}
        </label>
    @endforeach
    <div class="panel__hidden" data-hidden-slides hidden>
        <h3>Hidden slides</h3>
        <ul data-hidden-list></ul>
    </div>
</section>

@if ($stale)
    <div class="banner" role="status">
        <span>There are new commits since this Wrapped was built.</span>
        <button type="button" class="button button--primary" data-action="rebuild">Rebuild</button>
    </div>
@endif

<section class="build" data-build @if ($story !== null) hidden @endif>
    <h1>Building your Wrapped</h1>
    <p class="build__step" data-build-step>Starting…</p>
    <div class="build__bar" role="progressbar" aria-valuemin="0" aria-valuemax="{{ count($sections) }}" aria-valuenow="0" data-build-bar>
        <div class="build__fill" data-build-fill></div>
    </div>
    <p class="build__error" data-build-error hidden></p>
    <noscript><p>The page needs JavaScript to build. In the terminal: <code>php artisan wrapped</code></p></noscript>
</section>

@if ($story !== null)
    <main class="player" data-player aria-roledescription="carousel" aria-label="Your year">
        <div class="player__progress" data-progress>
            @foreach ($story->playOrder() as $slide)
                <span class="player__tick" data-tick="{{ $slide->id }}"><span class="player__tick-fill"></span></span>
            @endforeach
        </div>

        <div class="player__slides">
            @foreach ($story->playOrder() as $slide)
                @include('wrapped::slide', ['slide' => $slide, 'cards' => $cards])
            @endforeach
        </div>

        <button type="button" class="player__zone player__zone--back" data-action="back" aria-label="Previous slide"></button>
        <button type="button" class="player__zone player__zone--next" data-action="next" aria-label="Next slide"></button>
        <button type="button" class="player__pause" data-action="pause" aria-label="Pause">Pause</button>
    </main>

    @if ($notes !== [])
        <aside class="notes">
            <h2>Notes</h2>
            <ul>
                @foreach ($notes as $note)
                    <li class="notes__{{ $note['level'] === 'warning' ? 'warning' : 'info' }}">
                        {{ $note['message'] }}
                        @if (! empty($note['hint']))<br><small>{{ $note['hint'] }}</small>@endif
                    </li>
                @endforeach
            </ul>
        </aside>
    @endif
@endif
@endsection
