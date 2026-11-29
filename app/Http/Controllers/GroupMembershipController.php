<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Models\User;
use App\Services\GroupAdministration\GroupMembers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Manages membership of Users within a Group: adding, role changes (admin, user,
 * viewer) and removal, authorized against the group's own update permission.
 */
class GroupMembershipController extends Controller
{
    /**
     * Add a user to the group (optional with a role, default "user").
     */
    public function store(Request $request, Group $group, GroupMembers $members): RedirectResponse
    {
        $this->authorize('update', $group);

        $request->merge(['email' => strtolower((string) $request->input('email'))]);

        $validated = $request->validate([
            'email' => ['required', 'email', 'exists:users,email'],
            GroupMembers::FIELD_ROLE => GroupMembers::roleRules(required: false),
        ]);

        $user = User::where('email', $validated['email'])->firstOrFail();
        $members->add($group, $user, $validated[GroupMembers::FIELD_ROLE] ?? null);

        return redirect()->route('groups.show', $group);
    }

    /**
     * Update a member's role (admin, user or viewer).
     */
    public function update(Request $request, Group $group, User $user, GroupMembers $members): RedirectResponse
    {
        $this->authorize('update', $group);

        $validated = $request->validate([
            GroupMembers::FIELD_ROLE => GroupMembers::roleRules(required: true),
        ]);

        $members->changeRole($group, $user, $validated[GroupMembers::FIELD_ROLE]);

        return redirect()->route('groups.show', $group);
    }

    /**
     * Remove a user from the group.
     */
    public function destroy(Group $group, User $user): RedirectResponse
    {
        $this->authorize('update', $group);

        $group->users()->detach($user->id);

        return redirect()->route('groups.show', $group);
    }
}
