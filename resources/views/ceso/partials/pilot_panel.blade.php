{{-- Pilot activity panel (CLAUDE.md §23 Part A). Shown on the activity page for data_source = pilot. --}}
@if($activity->isPilot())
<div class="card border-primary shadow-sm mb-3" id="pilot-panel">
    <div class="card-header bg-primary text-white d-flex flex-wrap justify-content-between align-items-center gap-2">
        <strong><i class="fas fa-flask me-1"></i> Pilot activity · {{ $activity->institution_code }}</strong>
        <span class="small">Registered {{ $activity->registered_at?->format('M d, Y H:i') }}</span>
    </div>
    <div class="card-body small">
        <p class="mb-0 text-muted">Pilot records are validation data only: they are never used to train the models.</p>
    </div>
</div>
@endif
