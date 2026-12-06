@extends('layouts.public_form')

@section('content')
<div class="card shadow-sm">
    <div class="card-body">
        <h1 class="h5 fw-bold mb-1">{{ $activity->title }}</h1>
        <p class="text-muted small mb-3">{{ $activity->start_date?->format('F j, Y') }}</p>

        <div class="alert alert-light border small" id="consent-notice">
            <strong>{{ __('pilot.consent.heading') }}</strong> {{ __('pilot.consent.about') }}
            <p class="mb-1 mt-2"><strong>{{ __('pilot.consent.no_personal') }}</strong></p>
            <p class="mb-1">{{ __('pilot.consent.optional') }}</p>
            <p class="mb-0">{{ __('pilot.consent.questions') }}</p>
        </div>

        @if($errors->any())
            <div class="alert alert-danger small"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
        @endif

        <form method="POST" action="{{ route('public.feedback.store', $token) }}" autocomplete="off">
            @csrf
            <div class="hp" aria-hidden="true">
                <label for="website">Website</label>
                <input type="text" name="website" id="website" tabindex="-1" autocomplete="off">
            </div>

            <fieldset class="mb-3">
                <legend class="form-label fs-6 fw-semibold">{{ __('pilot.form.rating') }}</legend>
                <div class="rating-group d-flex flex-wrap gap-2" role="radiogroup">
                    @foreach(__('pilot.form.rating_labels') as $value => $label)
                        <input type="radio" class="btn-check" name="rating" id="rating-{{ $value }}" value="{{ $value }}" required @checked((int) old('rating') === $value)>
                        <label class="btn btn-outline-primary" for="rating-{{ $value }}">{{ $value }}<br><span class="small">{{ $label }}</span></label>
                    @endforeach
                </div>
            </fieldset>

            <div class="mb-3">
                <label for="comment" class="form-label fw-semibold">{{ __('pilot.form.comment') }}</label>
                <textarea name="comment" id="comment" rows="5" class="form-control" maxlength="{{ \App\Http\Controllers\Pilot\PublicFeedbackController::COMMENT_MAX }}">{{ old('comment') }}</textarea>
                <div class="form-text">{{ __('pilot.consent.no_personal') }} {{ __('pilot.form.comment_help') }}</div>
            </div>

            {{-- Both boxes are unchecked by default (Informed Consent 5); feedback is accepted either way. --}}
            <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" name="age_confirmed_18" value="1" id="age_confirmed_18">
                <label class="form-check-label" for="age_confirmed_18">{{ __('pilot.consent.age') }}</label>
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="consent_research" value="1" id="consent_research">
                <label class="form-check-label" for="consent_research">{{ __('pilot.consent.research') }}</label>
            </div>

            <button type="submit" class="btn btn-primary w-100">{{ __('pilot.form.submit') }}</button>
        </form>
    </div>
</div>
@endsection
