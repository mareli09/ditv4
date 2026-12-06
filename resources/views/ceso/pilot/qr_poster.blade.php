<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Feedback poster · {{ $activity->title }}</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        @page { size: A5 portrait; margin: 10mm; }
        body { background: #e9edf2; }
        .poster { background: #fff; width: 148mm; min-height: 210mm; margin: 16px auto; padding: 12mm; box-shadow: 0 2px 10px rgba(0,0,0,.15); text-align: center; }
        .poster img.qr { width: 80mm; height: 80mm; image-rendering: pixelated; }
        .poster .link { font-family: monospace; font-size: 9pt; word-break: break-all; }
        @media print {
            body { background: #fff; }
            .no-print { display: none !important; }
            .poster { box-shadow: none; margin: 0; width: auto; min-height: auto; padding: 0; }
        }
    </style>
</head>
<body>
    <div class="container no-print py-3" style="max-width: 148mm;">
        <a href="{{ route('ceso.activities.show', $activity) }}" class="btn btn-sm btn-outline-secondary">&larr; Back to activity</a>
        <button type="button" class="btn btn-sm btn-primary" onclick="window.print()">Print A5 poster</button>
        <div class="small text-muted mt-2">
            Feedback link open until {{ $activity->feedback_open_until?->format('M d, Y H:i') }}.
            Paper forms (same notice and two checkboxes) are the backup; encode them on the activity page.
        </div>
        @if($qrError)<div class="alert alert-warning small mt-2 mb-0">{{ $qrError }}</div>@endif
    </div>

    <div class="poster" id="poster">
        <div class="fw-bold text-uppercase small text-muted mb-1">4CESO · {{ __('pilot.form.title') }}</div>
        <h1 class="h4 fw-bold">{{ __('pilot.poster.heading') }}</h1>
        <h2 class="h6 mb-3">{{ $activity->title }}</h2>
        @if($qrImage)
            <img class="qr mb-2" src="{{ $qrImage }}" alt="QR code linking to the feedback form">
        @endif
        <p class="mb-1 small">{{ __('pilot.poster.scan') }}</p>
        <p class="link mb-3">{{ $url }}</p>
        <p class="small mb-2"><strong>{{ __('pilot.poster.no_login') }}</strong></p>
        <p class="small text-muted mb-0">{{ __('pilot.consent.short') }} {{ __('pilot.consent.no_personal') }}</p>
    </div>
</body>
</html>
