@php
    /** @var \Jtargosz\Wrapped\Story\Slide $slide */
@endphp
<section class="slide slide--{{ $slide->layout }} @if (! $slide->isPublic()) slide--private @endif"
         data-slide="{{ $slide->id }}"
         data-visibility="{{ $slide->visibility }}"
         aria-roledescription="slide"
         aria-label="{{ $slide->title }}">
    @if (! $slide->isPublic())
        <p class="slide__private">Only for you · not on cards</p>
    @endif

    <h2 class="slide__title">{{ $slide->title }}</h2>

    @if ($slide->headline !== null)
        <p class="slide__headline">{{ $slide->headline }}</p>
    @endif

    @if ($slide->layout === 'heatmap' && is_array($slide->values['heatmap'] ?? null))
        @php
            $max = 0;
            foreach ($slide->values['heatmap'] as $hours) {
                $max = max($max, ...array_map('intval', (array) $hours));
            }
            $days = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        @endphp
        <svg class="heatmap" viewBox="0 0 268 86" role="img" aria-label="Commits by weekday and hour">
            @foreach (array_values($slide->values['heatmap']) as $day => $hours)
                <text x="0" y="{{ $day * 11 + 9 }}" class="heatmap__day">{{ $days[$day] ?? '' }}</text>
                @foreach (array_values((array) $hours) as $hour => $count)
                    <rect x="{{ 26 + $hour * 10 }}" y="{{ $day * 11 }}" width="9" height="10" rx="2"
                          class="heatmap__cell"
                          fill-opacity="{{ $max > 0 && $count > 0 ? round(0.15 + 0.85 * $count / $max, 2) : 0.06 }}"><title>{{ $days[$day] ?? '' }} {{ sprintf('%02d:00', $hour) }}: {{ $count }}</title></rect>
                @endforeach
            @endforeach
            @foreach ([0, 6, 12, 18, 23] as $hour)
                <text x="{{ 26 + $hour * 10 }}" y="85" class="heatmap__hour">{{ $hour }}</text>
            @endforeach
        </svg>
    @endif

    {{-- The badge lines are the console's version of the list below. --}}
    @if ($slide->layout !== 'badges')
        <div class="slide__lines">
            @foreach ($slide->lines as $line)
                <p>{{ $line }}</p>
            @endforeach
        </div>
    @endif

    @if ($slide->layout === 'badges')
        <ul class="badges">
            @foreach ((array) ($slide->values['badges'] ?? []) as $badge)
                <li class="badge"><strong>{{ $badge['name'] }}</strong><span>{{ $badge['text'] }}</span></li>
            @endforeach
        </ul>
    @endif

    <div class="slide__tools">
        {{-- Only slides of the public story have a card. --}}
        @if ($slide->isPublic() && in_array($slide->id, $cards ?? [], true))
            <button type="button" class="link" data-share-card="{{ $slide->id }}">Share card</button>
        @endif
        <button type="button" class="link" data-hide-slide="{{ $slide->id }}">Hide this slide</button>
    </div>
</section>
