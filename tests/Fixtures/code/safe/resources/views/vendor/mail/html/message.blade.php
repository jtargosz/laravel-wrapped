{{-- Laravel's published mail template (Koel). It prints pre-rendered Markdown. --}}
<x-mail::layout>
{!! $slot !!}

@isset($subcopy)
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
@endisset
</x-mail::layout>
