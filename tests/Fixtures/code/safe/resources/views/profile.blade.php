<form method="POST" action="/profile">
    {!! csrf_field() !!}
    {!! method_field('PUT') !!}
</form>

{!! $users->appends(request()->query())->links() !!}

<p>{!! __('Read the <a href="/terms">terms</a>') !!}</p>

{{-- {!! $commented !!} --}}

{{-- Real-app regressions (BookStack): escaped inside, line breaks kept. --}}
<p>{!! nl2br(e($comment->text)) !!}</p>
<p>{!! nl2br(htmlentities(session()->get('success'))) !!}</p>
<p>{!! htmlspecialchars($name, ENT_QUOTES) !!}</p>

{{-- scorecard-ignore blade-unescaped-output: sanitized with HTMLPurifier when saved --}}
<article>{!! $post->body_html !!}</article>

{{-- Real-app regressions (Pixelfed, Monica): fixed strings and class constants. --}}
<input type="checkbox" name="hidden" {!! $filter->hidden ? 'checked=""' : '' !!}>
<span>{!! \App\Http\Middleware\InsertServerGenerationTime::MARKER !!}</span>

{{-- Real-app regressions (Coolify): sanitizers and the Fortify QR code. --}}
<div>{!! Purify::clean($exception->getMessage()) !!}</div>
<div>{!! clean($post->body, 'youtube') !!}</div>
<div>{!! request()->user()->twoFactorQrCodeSvg() !!}</div>

{{-- Blade prints verbatim blocks and echoes escaped with @ as text, for example for Vue. --}}
@verbatim
    <div id="app">{!! $vueRaw !!}</div>
@endverbatim
<p>@{!! $raw !!}</p>

{{-- Starter kit regressions (Jetstream, Livewire starter kit): the attribute bag and the QR code. --}}
<input type="checkbox" {!! $attributes->merge(['class' => 'rounded border-gray-300 shadow-sm']) !!}>
<button {!! $attributes->class(['btn', 'btn-primary' => $primary])->merge(['type' => 'submit']) !!}>Save</button>
<div {!! $attributes->filter(fn ($value, $key) => str_starts_with($key, 'wire:')) !!}></div>
<div class="qr">{!! $qrCodeSvg !!}</div>

{{-- Jetstream's registration form: translation parameters built from route() and __(). --}}
{!! __('I agree to the :terms_of_service and :privacy_policy', [
        'terms_of_service' => '<a target="_blank" href="'.route('terms.show').'" class="underline text-sm">'.__('Terms of Service').'</a>',
        'privacy_policy' => '<a target="_blank" href="'.route('policy.show').'" class="underline text-sm">'.__('Privacy Policy').'</a>',
]) !!}
<a href="{!! route('users.show', $user) !!}">{{ $user->name }}</a>
<img src="{!! asset('img/logo.svg') !!}" alt="">
