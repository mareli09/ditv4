@props(['id' => 'consent_research'])
{{-- RA 10173: research use of comments needs explicit, opt-in consent (unchecked by default) --}}
<div class="form-check mb-3">
    <input class="form-check-input" type="checkbox" name="consent_research" value="1" id="{{ $id }}">
    <label class="form-check-label small" for="{{ $id }}">
        I agree that my comment may be analysed anonymously (without my name) to help 4CESO improve outreach programs.
        This is optional and does not affect my participation.
    </label>
</div>
