<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex, nofollow">
    <title>Expert rating — outreach activity profiles</title>
    <style>
        @page { size: A4; margin: 16mm 15mm; }
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: 11pt; color: #111; margin: 0; }
        .page { page-break-after: always; padding: 4mm 0; }
        .page:last-child { page-break-after: auto; }
        h1 { font-size: 16pt; margin: 0 0 4mm; }
        h2 { font-size: 13pt; margin: 5mm 0 2mm; border-bottom: 1px solid #999; padding-bottom: 1mm; }
        .code { float: right; font-size: 18pt; font-weight: bold; border: 2px solid #111; padding: 1mm 4mm; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 3mm; }
        th, td { border: 1px solid #999; padding: 1.5mm 2mm; text-align: left; vertical-align: top; }
        th { background: #f1f1f1; width: 38%; font-weight: 600; }
        .rubric th { width: auto; text-align: center; }
        .rubric td.box { width: 12mm; text-align: center; }
        ul { margin: 0; padding-left: 5mm; }
        .note { font-size: 9pt; color: #444; }
        .toolbar { position: sticky; top: 0; background: #fff8e1; border-bottom: 1px solid #e0c97a; padding: 3mm; font-size: 10pt; }
        @media print { .toolbar { display: none; } }
    </style>
</head>
<body>
<div class="toolbar">Use your browser's <strong>Print</strong> (Ctrl+P) and choose <strong>Save as PDF</strong>: one profile per page.
    <button onclick="window.print()">Print / Save as PDF</button></div>

<div class="page">
    <h1>Expert rating of outreach activity profiles</h1>
    <p>Thank you for taking part. Each of the following pages describes one outreach activity (profile codes VP-01 to
        VP-{{ sprintf('%02d', $profiles->count()) }}). The activities are <strong>simulated for research purposes</strong>; they do not
        describe real people or communities.</p>
    <p>For each profile, please score the four criteria of the rubric from <strong>1</strong> to <strong>4</strong> on the rating sheet,
        using only the information on the page:</p>
    <table class="rubric">
        <tr><th>Criterion</th><th>1</th><th>4</th></tr>
        <tr><td>Objectives achieved</td><td>none met</td><td>all met, with evidence</td></tr>
        <tr><td>Beneficiary outcomes</td><td>no evidence of benefit</td><td>clear documented benefit</td></tr>
        <tr><td>Implementation quality</td><td>major deviations from plan</td><td>delivered as planned</td></tr>
        <tr><td>Sustainability</td><td>no continuation</td><td>continuation committed / follow-up scheduled</td></tr>
    </table>
    <p class="note">Rubric {{ config('ml.rubric_version') }}. Scores 2 and 3 lie between the two descriptions. Please rate each profile
        independently and do not discuss the profiles with other experts until all sheets are returned.</p>
</div>

@foreach($profiles as $p)
    @php $d = $p->profile; @endphp
    <div class="page">
        <div class="code">{{ $p->profile_code }}</div>
        <h1>Outreach activity profile</h1>

        <h2>Activity</h2>
        <table>
            <tr><th>Program type</th><td>{{ $d['program_type'] }}</td></tr>
            <tr><th>Partner community</th><td>{{ $d['partner_community_type'] }}</td></tr>
            <tr><th>Beneficiary group</th><td>{{ $d['beneficiary_group'] }}</td></tr>
            <tr><th>Academic year</th><td>{{ $d['academic_year'] ?? '—' }}</td></tr>
        </table>

        <h2>Participation and evaluation</h2>
        <table>
            <tr><th>Participants (actual / target)</th><td>{{ $d['actual_participants'] }} / {{ $d['target_participants'] }}
                @if($d['attendance_rate_pct'] !== null) ({{ $d['attendance_rate_pct'] }}%) @endif</td></tr>
            <tr><th>Evaluation forms returned</th><td>{{ $d['evaluation_responses'] }}
                @if($d['response_rate_pct'] !== null) ({{ $d['response_rate_pct'] }}% of participants) @endif</td></tr>
            <tr><th>Mean rating</th><td>{{ $d['mean_rating'] !== null ? number_format($d['mean_rating'], 2) : '—' }} out of {{ $d['rating_scale_max'] }}
                @if($d['rating_pct'] !== null) (= {{ $d['rating_pct'] }}% of the scale) @endif</td></tr>
            <tr><th>Mean satisfaction</th><td>{{ $d['mean_satisfaction'] !== null ? number_format($d['mean_satisfaction'], 2) : '—' }} out of {{ $d['rating_scale_max'] }}
                @if($d['satisfaction_pct'] !== null) (= {{ $d['satisfaction_pct'] }}% of the scale) @endif</td></tr>
            <tr><th>Participant comments (tone)</th><td>
                @if($d['sentiment'])
                    {{ $d['sentiment']['n'] }} comments: {{ $d['sentiment']['positive'] }}% positive, {{ $d['sentiment']['neutral'] }}% neutral,
                    {{ $d['sentiment']['negative'] }}% negative
                @else — @endif</td></tr>
            <tr><th>Recurring themes</th><td>{{ $d['concerns'] ? implode('; ', $d['concerns']) : '—' }}</td></tr>
        </table>

        <h2>Sample comments</h2>
        @if($d['comments'])
            <ul>@foreach($d['comments'] as $c)<li>“{{ $c }}”</li>@endforeach</ul>
        @else <p>—</p> @endif

        <h2>From the activity report</h2>
        <table>
            <tr><th>Objectives achieved</th><td>{{ $d['objectives_achieved'] ?? '—' }}</td></tr>
            <tr><th>Outcomes</th><td>{{ $d['statements']['outcomes'] }}</td></tr>
            <tr><th>Implementation</th><td>{{ $d['statements']['implementation'] }}</td></tr>
            <tr><th>Sustainability</th><td>{{ $d['statements']['sustainability'] }}</td></tr>
        </table>

        <table class="rubric">
            <tr><th>Your scores for {{ $p->profile_code }} (1–4)</th><th>Objectives</th><th>Outcomes</th><th>Implementation</th><th>Sustainability</th></tr>
            <tr><td class="note">Write them on the rating sheet as well.</td><td class="box">&nbsp;</td><td class="box">&nbsp;</td><td class="box">&nbsp;</td><td class="box">&nbsp;</td></tr>
        </table>
    </div>
@endforeach
</body>
</html>
