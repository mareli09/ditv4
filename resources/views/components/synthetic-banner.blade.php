@props(['show' => true])
@if($show)
<div {{ $attributes->merge(['class' => 'alert mb-3 d-flex align-items-center gap-2']) }}
     style="background:#fff3cd;border:1px solid #ffe69c;color:#664d03;" role="alert">
    <i class="fas fa-flask"></i>
    <strong>{{ config('ml.synthetic_banner') }}</strong>
</div>
@endif
