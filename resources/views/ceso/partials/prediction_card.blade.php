{{-- Activity detail: predicted class, probability bars, top factors, disclaimer, actual vs predicted (CESO only) --}}
<div class="card shadow-sm mb-4" style="border-left: 4px solid #6f42c1;">
    <div class="card-header bg-light d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h5 class="mb-0 fs-6"><i class="fas fa-brain me-2"></i>Effectiveness Classification (Decision Support)</h5>
        @if($prediction)
            <small class="text-muted">
                {{ $prediction->model?->algorithmName() }} · {{ $prediction->created_at?->format('M d, Y H:i') }}
            </small>
        @endif
    </div>
    <div class="card-body">
        <x-ml-disclaimer />
        @if($prediction?->model?->run?->uses_synthetic && !$activity->is_synthetic)
            <x-synthetic-banner />
        @endif

        @if(!$prediction)
            <p class="text-muted mb-2">
                No prediction yet for this activity.
                {{ \App\Models\MlModel::active() ? 'Run "Classify activities" on the ML Predictions page.' : 'No trained model yet — ask IT to train and activate one.' }}
            </p>
            @if($finalLabel)
                <p class="mb-0">Final label (rubric): <x-class-badge :value="$finalLabel->final_class" :full="true" /></p>
            @endif
        @else
            <div class="row g-4">
                <div class="col-md-4">
                    <div class="text-muted small mb-1">Predicted class</div>
                    <x-class-badge :value="$prediction->predicted_class" :full="true" class="fs-6 text-wrap text-start" />
                    @if($finalLabel)
                        <div class="text-muted small mt-3 mb-1">Final label (rubric, {{ $finalLabel->method }})</div>
                        <x-class-badge :value="$finalLabel->final_class" :full="true" class="fs-6 text-wrap text-start" />
                        <div class="mt-2 small">
                            @if($finalLabel->final_class === $prediction->predicted_class)
                                <span class="text-success"><i class="fas fa-check"></i> Prediction matches the final label</span>
                            @else
                                <span class="text-danger"><i class="fas fa-xmark"></i> Prediction differs from the final label</span>
                            @endif
                        </div>
                    @endif
                </div>
                <div class="col-md-4">
                    <div class="text-muted small mb-2">Class probabilities</div>
                    @foreach(config('ml.classes') as $c)
                        @php($p = (float) ($prediction->probabilities[$c] ?? 0))
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <span class="small" style="width: 80px;">{{ $c }}</span>
                            <div class="progress flex-grow-1" style="height: 14px;">
                                <div class="progress-bar bg-{{ ['HIGH' => 'success', 'MODERATE' => 'warning', 'LOW' => 'danger'][$c] }}"
                                     style="width: {{ round($p * 100) }}%"></div>
                            </div>
                            <span class="small" style="width: 40px;">{{ round($p * 100) }}%</span>
                        </div>
                    @endforeach
                </div>
                <div class="col-md-4">
                    <div class="text-muted small mb-2">Top factors <span class="badge bg-light text-dark border">Explainability (optional)</span></div>
                    @if(!empty($prediction->top_factors))
                        <ul class="list-unstyled small mb-0">
                            @foreach($prediction->top_factors as $f)
                                <li class="mb-1">
                                    <i class="fas fa-{{ $f['contribution'] >= 0 ? 'arrow-up text-success' : 'arrow-down text-danger' }} me-1"></i>
                                    <strong>{{ $f['feature'] }}</strong>
                                    @if(!is_null($f['value']))= {{ is_numeric($f['value']) ? round($f['value'], 2) : $f['value'] }}@endif
                                    <span class="text-muted">({{ sprintf('%+.2f', $f['contribution']) }} toward {{ $prediction->predicted_class }})</span>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="small text-muted mb-0">Feature contributions are turned off (ML_ENABLE_XAI).</p>
                    @endif
                </div>
            </div>
        @endif
    </div>
</div>
