<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class CommunityController extends Controller
{
    public function create()
    {
        return view('community.register');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'last_name' => 'required|string',
            'first_name' => 'required|string',
            'middle_name' => 'nullable|string',
            'age' => 'nullable|integer',
            'gender' => 'nullable|string',
            'address' => 'required|string',
            'barangay' => 'required|string',
            'email' => 'required|email|unique:users',
            'phone' => 'required|string',
            'password' => ['required', 'string', 'confirmed', \Illuminate\Validation\Rules\Password::defaults()],
            'joined' => 'nullable|string',
            'privacy' => 'required|accepted'
        ]);

        // Create user account and community profile together
        User::create([
            'name' => $validated['first_name'] . ' ' . $validated['last_name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role' => 'Community',
            'is_active' => 1,
            'last_name' => $validated['last_name'],
            'first_name' => $validated['first_name'],
            'middle_name' => $validated['middle_name'] ?? null,
            'age' => $validated['age'] ?? null,
            'gender' => $validated['gender'] ?? null,
            'address' => $validated['address'],
            'barangay' => $validated['barangay'],
            'phone' => $validated['phone'],
            'previously_joined' => ($validated['joined'] ?? null) === 'yes' ? 1 : 0
        ]);

        return redirect()->route('login')->with('success', 'Registration successful! You can now log in with your email and the password you chose.');
    }
}

