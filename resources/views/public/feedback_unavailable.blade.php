@extends('layouts.public_form')

@section('title', __('pilot.form.unavailable_title'))

@section('content')
<div class="card shadow-sm"><div class="card-body text-center py-5">
    <h1 class="h5 fw-bold">{{ __('pilot.form.unavailable_title') }}</h1>
    <p class="mb-0">{{ $notYet ? __('pilot.form.not_yet') : __('pilot.form.unavailable') }}</p>
</div></div>
@endsection
