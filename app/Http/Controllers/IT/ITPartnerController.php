<?php

namespace App\Http\Controllers\IT;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\PartnerInstitution;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * IT: partner institutions (PHEI-1…3) and their coordinator / rater accounts (CLAUDE.md §23 A1).
 * Partner accounts are CESO-role users with a partner_institution_id: scoped to one institution.
 * Every change is audit-logged. This is the only page that shows the institutions' real names.
 */
class ITPartnerController extends Controller
{
    public function index()
    {
        Gate::authorize('ml.manage');

        return view('it.partners.index', [
            'institutions' => PartnerInstitution::withCount('users')
                ->with(['users' => fn ($q) => $q->orderBy('name')])
                ->orderBy('code')->get(),
        ]);
    }

    public function storeInstitution(Request $request)
    {
        Gate::authorize('ml.manage');
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', 'regex:/^PHEI-\d{1,3}$/', 'unique:partner_institutions,code'],
            'name' => 'required|string|max:255',
        ], ['code.regex' => 'Use the study code format PHEI-1, PHEI-2, PHEI-3 …']);

        $institution = PartnerInstitution::create($data + ['is_active' => true]);
        AuditLog::record('partner.institution.create', $institution, ['code' => $institution->code]);

        return back()->with('success', "Partner institution {$institution->code} created.");
    }

    public function updateInstitution(Request $request, PartnerInstitution $institution)
    {
        Gate::authorize('ml.manage');
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'is_active' => 'required|boolean',
        ]);
        $changes = array_keys(array_diff_assoc(
            ['name' => $data['name'], 'is_active' => (int) $data['is_active']],
            ['name' => $institution->name, 'is_active' => (int) $institution->is_active]
        ));
        $institution->update($data);
        // the real name is not written to the audit log, only which fields changed
        AuditLog::record('partner.institution.update', $institution, ['code' => $institution->code, 'changed' => $changes,
            'is_active' => (bool) $institution->is_active]);

        return back()->with('success', "Partner institution {$institution->code} updated.");
    }

    public function storeAccount(Request $request, PartnerInstitution $institution)
    {
        Gate::authorize('ml.manage');
        if (!$institution->is_active) {
            return back()->withErrors(["{$institution->code} is inactive. Activate it before adding accounts."]);
        }
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()],
            'account_type' => ['required', Rule::in(['coordinator', 'rater'])],
        ]);

        // coordinators and raters are both CESO-role users scoped to their institution
        $user = new User([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => 'CESO',
            'is_active' => true,
            'partner_institution_id' => $institution->id,
        ]);
        $user->email_verified_at = now(); // created by IT; the address was checked when the account was requested
        $user->save();
        AuditLog::record('partner.account.create', $user, ['institution' => $institution->code, 'type' => $data['account_type']]);

        return back()->with('success', "Account created for {$institution->code} ({$data['account_type']}).");
    }

    public function deactivateAccount(User $user)
    {
        return $this->setActive($user, false);
    }

    public function activateAccount(User $user)
    {
        return $this->setActive($user, true);
    }

    private function setActive(User $user, bool $active)
    {
        Gate::authorize('ml.manage');
        abort_unless($user->isPartner(), 404);
        $user->update(['is_active' => $active]);
        AuditLog::record($active ? 'partner.account.activate' : 'partner.account.deactivate', $user,
            ['institution' => $user->partnerInstitution?->code]);

        return back()->with('success', 'Account ' . ($active ? 'activated' : 'deactivated') . '.');
    }
}
