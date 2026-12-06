@props(['id' => 'consent_research'])
{{-- RA 10173 + CLAUDE.md rule 9: research use needs explicit opt-in consent AND age 18+ (both unchecked by default) --}}
<div class="mb-3">
    <div class="form-check">
        <input class="form-check-input" type="checkbox" name="age_confirmed_18" value="1" id="{{ $id }}-age">
        <label class="form-check-label small" for="{{ $id }}-age">{{ __('pilot.consent.age') }}</label>
    </div>
    <div class="form-check">
        <input class="form-check-input" type="checkbox" name="consent_research" value="1" id="{{ $id }}">
        <label class="form-check-label small" for="{{ $id }}">{{ __('pilot.consent.research') }}</label>
    </div>
    <div class="form-text">{{ __('pilot.consent.optional') }}</div>
</div>
