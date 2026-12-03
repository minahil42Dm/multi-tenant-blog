<?php

namespace App\Http\Controllers\Writer;

use App\Http\Controllers\Controller;
use App\Http\Requests\Writer\ProfileUpdateRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function edit(): Response
    {
        $writer = auth('writer')->user();

        return Inertia::render('Writer/Profile/Edit', [
            'profile' => [
                'name' => $writer->name,
                'email' => $writer->email,
                'role' => $writer->role?->value,
            ],
        ]);
    }

    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $writer = $request->writer();
        $writer->name = $request->validated('name');

        if (filled($request->validated('password'))) {
            $writer->password = $request->validated('password');
        }

        try {
            $writer->save();
        } catch (AuthorizationException) {
            return back()->with('error', 'Email and password changes are not allowed while impersonating.');
        }

        return back()->with('success', 'Profile saved.');
    }
}
