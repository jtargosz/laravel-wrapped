<h1>{{ $user->name }}</h1>

<div class="bio">{!! $user->bio !!}</div>

<p>You searched for {!! request('q') !!}</p>

<p>{!! __('welcome', ['name' => $user->name]) !!}</p>

<input name="bio" {!! $user->admin ? $user->bio : '' !!}>

<script>window.settings = {!! json_encode($user->settings) !!};</script>

<h2 title="{!! $attributes->get('title') !!}">{{ $user->name }}</h2>

{{-- Concatenations are checked part by part. --}}
<p>{!! $bio.$posts->links() !!}</p>
<p>{!! __('Hi').$name !!}</p>
<p>{!! e($a).strip_tags($b) !!}</p>
<p>{!! __('Hello '.$name) !!}</p>
<div {!! $attributes->merge(['data-id' => $id], false) !!}></div>
<a href="{!! url('/search?q='.$q) !!}">Search again</a>
