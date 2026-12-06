{{-- Pilot activity panel (CLAUDE.md §23 Part A). Shown on the activity page for data_source = pilot. --}}
@if($activity->isPilot())
<div class="card border-primary shadow-sm mb-3" id="pilot-panel">
    <div class="card-header bg-primary text-white d-flex flex-wrap justify-content-between align-items-center gap-2">
        <strong><i class="fas fa-flask me-1"></i> Pilot activity · {{ $activity->institution_code }}</strong>
        <span class="small">Registered {{ $activity->registered_at?->format('M d, Y H:i') }}</span>
    </div>
    <div class="card-body small">
        <p class="text-muted">Pilot records are validation data only: they are never used to train the models.</p>

        @php
            $fbAll = $activity->feedback()->count();
            $fbEligible = $activity->feedback()->researchEligible()->count();
        @endphp
        <div class="border rounded p-3 mb-3" id="pilot-feedback">
            <div class="fw-bold mb-1"><i class="fas fa-qrcode me-1"></i> Participant feedback</div>
            @if($activity->feedback_token)
                <div class="input-group input-group-sm mb-2">
                    <span class="input-group-text">Link</span>
                    <input type="text" class="form-control" readonly value="{{ route('public.feedback.show', $activity->feedback_token) }}" onclick="this.select()">
                    @if(auth()->user()->role === 'CESO')
                        <a class="btn btn-outline-primary" href="{{ route('ceso.activities.qr', $activity) }}" target="_blank" rel="noopener">QR code &amp; A5 poster</a>
                        <a class="btn btn-outline-primary" href="{{ route('ceso.activities.paper-feedback', $activity) }}">Encode paper forms</a>
                    @endif
                </div>
                <div class="text-muted">Open from the activity day until {{ $activity->feedback_open_until?->format('M d, Y H:i') }}.
                    Feedback received: <strong>{{ $fbAll }}</strong> (research-eligible, consent and 18+: <strong>{{ $fbEligible }}</strong>).</div>
            @else
                <div class="text-muted">No feedback link for this activity.</div>
            @endif
        </div>

        @unless($blinded ?? true)
            <div class="border rounded p-3" id="early-forecast">
                <div class="fw-bold mb-1"><i class="fas fa-lock me-1"></i> Early forecast <span class="badge bg-warning text-dark ms-1">exploratory, low confidence</span></div>
                <x-ml-disclaimer />
                @if(!$forecast)
                    <p class="mb-0 text-muted">No early forecast yet. It is made right after registration and needs an active
                        early-forecast model; if none can be made before the activity starts it is recorded as missed.</p>
                @elseif($forecast->status === 'missed')
                    <p class="mb-0"><span class="badge bg-secondary">missed</span> No forecast could be made before the activity
                        started (recorded {{ $forecast->created_at?->format('M d, Y H:i') }}).</p>
                @else
                    <div class="row g-3 align-items-center">
                        <div class="col-md-4">
                            <div class="text-muted">Forecast class (locked {{ $forecast->created_at?->format('M d, Y H:i') }})</div>
                            <x-class-badge :value="$forecast->predicted_class" :full="true" class="fs-6 text-wrap text-start" />
                        </div>
                        <div class="col-md-8">
                            @foreach(config('ml.classes') as $c)
                                @php($p = (float) ($forecast->probabilities[$c] ?? 0))
                                <div class="d-flex align-items-center gap-2 mb-1">
                                    <span style="width:90px">{{ $c }}</span>
                                    <div class="progress flex-grow-1" style="height:10px" role="progressbar" aria-label="{{ $c }} probability"
                                         aria-valuenow="{{ round($p * 100) }}" aria-valuemin="0" aria-valuemax="100">
                                        <div class="progress-bar" style="width: {{ round($p * 100) }}%"></div>
                                    </div>
                                    <span style="width:44px" class="text-end">{{ round($p * 100) }}%</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <p class="text-muted mt-2 mb-0">
                        Model: {{ $forecast->model?->algorithmName() }} ({{ $forecast->model?->version }}).
                        Made from information available before the activity only; the forecast is locked and can never be
                        edited or regenerated. Feature snapshot SHA-256: <code>{{ substr((string) $forecast->features_sha256, 0, 16) }}…</code>
                    </p>
                @endif
            </div>
        @endunless
    </div>
</div>
@endif
