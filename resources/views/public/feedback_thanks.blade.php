@extends('layouts.public_form')

@section('title', __('pilot.form.thanks_title'))

@section('content')
<div class="card shadow-sm"><div class="card-body text-center py-5">
    <h1 class="h4 fw-bold">{{ __('pilot.form.thanks_title') }}</h1>
    <p class="mb-0">{{ __('pilot.form.thanks') }}</p>
</div></div>
@endsection
