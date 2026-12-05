<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\User;
use App\Support\Entitlements;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class SettingsController extends Controller
{
    public function index(Request $request): Response
    {
        $merchant = $request->user()->merchant;

        return Inertia::render('Settings/Index', [
            'merchant' => $merchant->only(['id', 'business_name', 'phone', 'email', 'country', 'city', 'address', 'timezone', 'default_currency']),
            'channelCount' => $merchant->channels()->where('is_active', true)->count(),
            'timezones' => \DateTimeZone::listIdentifiers(),
            'user' => $request->user()->only('id', 'name', 'email'),
            'agents' => User::role('agent')->where('merchant_id', $merchant->id)->get(['id', 'name', 'email', 'created_at']),
            'teamLimit' => $merchant->entitlements()->limit('team_members'),
            'teamCount' => $merchant->entitlements()->teamCount(),
        ]);
    }

    public function storeAgent(Request $request): RedirectResponse
    {
        $merchant = $request->user()->merchant;

        if (! $merchant->entitlements()->canAddTeamMember()) {
            $limit = $merchant->entitlements()->limit('team_members');

            return back()->withErrors(['email' => "Your plan includes {$limit} team members. Remove someone or upgrade to add more."]);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => ['required', 'string', Rules\Password::defaults()],
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'merchant_id' => $merchant->id,
        ]);

        $user->forceFill(['email_verified_at' => now()])->save();
        $user->assignRole(Role::findOrCreate('agent', 'web'));

        ActivityLog::record($merchant->id, 'agent.invited', "Invited new agent: {$user->name}.", 'User', $user->id, ['name' => $user->name]);

        return back()->with('success', 'Agent added successfully.');
    }

    public function destroyAgent(Request $request, User $agent): RedirectResponse
    {
        $merchant = $request->user()->merchant;

        // Only staff of this merchant, never the owner.
        abort_unless((int) $agent->merchant_id === (int) $merchant->id && (int) $agent->id !== (int) $merchant->user_id, 404);

        ActivityLog::record($merchant->id, 'agent.removed', "Removed agent: {$agent->name}.", 'User', $agent->id, ['name' => $agent->name]);
        $agent->delete();

        return back()->with('success', 'Agent removed successfully.');
    }

    public function subscription(Request $request): Response
    {
        $merchant = $request->user()->merchant;

        return Inertia::render('Subscription/Index', [
            'plan' => $merchant->entitlements()->toArray(),
            'plans' => Entitlements::catalogue(),
            'salesEmail' => config('plans.sales_email'),
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $merchant = $request->user()->merchant;

        $validated = $request->validate([
            'business_name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'city' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:500',
            'country' => 'nullable|string|max:100',
            'timezone' => ['nullable', 'string', 'timezone:all'],
        ]);

        $merchant->update($validated);
        ActivityLog::record($merchant->id, 'settings.profile_updated', 'Updated business profile settings.');

        return back()->with('success', 'Business profile updated.');
    }

    public function updateAccount(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,'.$user->id,
            'current_password' => 'nullable|required_with:password|current_password',
            'password' => ['nullable', 'confirmed', Rules\Password::defaults()],
        ]);

        $user->fill(['name' => $validated['name'], 'email' => $validated['email']]);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        if (! empty($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }

        $emailChanged = $user->isDirty('email');
        $user->save();

        if ($emailChanged) {
            $user->sendEmailVerificationNotification();
        }

        ActivityLog::record($user->merchant->id, 'settings.account_updated', 'Updated personal account settings.');

        return back()->with('success', 'Account updated.');
    }
}
