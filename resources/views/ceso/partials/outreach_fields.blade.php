{{-- 4CESO outreach record fields (activity = ML unit of analysis). $activity is null on create. --}}
@php($a = $activity ?? null)
{{-- pilot activities (§23 A2): required fields marked, institution fixed to the partner's study code --}}
@php($pilotInst = $a ? ($a->isPilot() ? $a->partnerInstitution : null) : auth()->user()->partnerInstitution)
@php($req = $pilotInst ? ' <span class="text-danger" title="required for pilot activities">*</span>' : '')
<h5 class="mt-4">Outreach Record <small class="text-muted fs-6">(used for decision support)</small></h5>
<div class="card mb-3">
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label">Program (Project){!! $req !!}</label>
                <select name="project_id" class="form-select" @required($pilotInst)>
                    <option value="">— Not linked to a program —</option>
                    @foreach($projects as $project)
                        <option value="{{ $project->id }}" @selected(old('project_id', $a?->project_id) == $project->id)>{{ $project->title }}</option>
                    @endforeach
                </select>
                <small class="text-muted">Runs of the same program are compared over time.</small>
            </div>
            <div class="col-md-3">
                <label class="form-label">Institution Code</label>
                @if($pilotInst)
                    <input type="text" class="form-control" value="{{ $pilotInst->code }}" readonly aria-label="Institution code">
                @else
                <input type="text" name="institution_code" class="form-control" maxlength="10"
                    value="{{ old('institution_code', $a?->institution_code ?? config('ml.institution_code')) }}">
                @endif
            </div>
            <div class="col-md-3">
                <label class="form-label">Academic Year</label>
                <input type="text" name="academic_year" class="form-control" placeholder="2025-2026" maxlength="9"
                    value="{{ old('academic_year', $a?->academic_year) }}">
            </div>

            <div class="col-md-4">
                <label class="form-label">Program Type{!! $req !!}</label>
                <select name="program_type" class="form-select" @required($pilotInst)>
                    <option value="">—</option>
                    @foreach(config('ml.program_types') as $opt)
                        <option value="{{ $opt }}" @selected(old('program_type', $a?->program_type) === $opt)>{{ $opt }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label">Partner Community Type{!! $req !!}</label>
                <select name="partner_community_type" class="form-select" @required($pilotInst)>
                    <option value="">—</option>
                    @foreach(config('ml.partner_community_types') as $opt)
                        <option value="{{ $opt }}" @selected(old('partner_community_type', $a?->partner_community_type) === $opt)>{{ $opt }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label">Beneficiary Group{!! $req !!}</label>
                <select name="beneficiary_group" class="form-select" @required($pilotInst)>
                    <option value="">—</option>
                    @foreach(config('ml.beneficiary_groups') as $opt)
                        <option value="{{ $opt }}" @selected(old('beneficiary_group', $a?->beneficiary_group) === $opt)>{{ $opt }}</option>
                    @endforeach
                </select>
            </div>

            <div class="col-md-4">
                <label class="form-label">College</label>
                <input type="text" name="college" class="form-control" value="{{ old('college', $a?->college) }}">
            </div>
            <div class="col-md-4">
                <label class="form-label">City{!! $req !!} <small class="text-muted">(city only, no street address)</small></label>
                <input type="text" name="city" class="form-control" maxlength="100" @required($pilotInst) value="{{ old('city', $a?->city) }}">
            </div>
            <div class="col-md-4">
                <label class="form-label">Target Participants{!! $req !!}</label>
                <input type="number" name="target_participants" class="form-control" min="1" @required($pilotInst)
                    value="{{ old('target_participants', $a?->target_participants) }}">
            </div>

            @if($a)
            <div class="col-md-4">
                <label class="form-label">Objectives Achieved <small class="text-muted">(after the activity)</small></label>
                <select name="objectives_achieved" class="form-select">
                    <option value="">— Not yet assessed —</option>
                    @foreach(config('ml.objectives_achieved') as $opt)
                        <option value="{{ $opt }}" @selected(old('objectives_achieved', $a->objectives_achieved) === $opt)>{{ $opt }}</option>
                    @endforeach
                </select>
                <small class="text-muted">Label evidence for raters only — never an ML input.</small>
            </div>
            @endif
        </div>
    </div>
</div>
