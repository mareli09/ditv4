@props(['value' => null, 'full' => false])
@php($colors = ['HIGH' => 'success', 'MODERATE' => 'warning text-dark', 'LOW' => 'danger'])
@if($value)
<span {{ $attributes->merge(['class' => 'badge bg-' . ($colors[$value] ?? 'secondary')]) }}
      title="{{ config('ml.class_names.' . $value) }}">{{ $full ? config('ml.class_names.' . $value) : $value }}</span>
@else
<span class="badge bg-light text-muted border">—</span>
@endif
