<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\User;
use App\Services\GroupAdministration\GroupMembers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * REST-API für Gruppenmitgliedschaften, gespiegelt von GroupMembershipController:
 * Hinzufügen (per E-Mail, optional mit Rolle, Standard "user"), Rolle ändern
 * ("admin", "user" oder "viewer") und Entfernen – jeweils nur für Admins der Gruppe.
 */
class GroupMembershipController extends Controller
{
    public function store(Request $request, Group $group, GroupMembers $members): JsonResponse
    {
        $this->authorize('update', $group);

        $request->merge(['email' => strtolower((string) $request->input('email'))]);

        $validated = $request->validate([
            'email' => ['required', 'email', 'exists:users,email'],
            GroupMembers::FIELD_ROLE => GroupMembers::roleRules(required: false),
        ]);

        $user = User::where('email', $validated['email'])->firstOrFail();
        $members->add($group, $user, $validated[GroupMembers::FIELD_ROLE] ?? null);

        return response()->json($group->load('users'), 201);
    }

    public function update(Request $request, Group $group, User $user, GroupMembers $members): JsonResponse
    {
        $this->authorize('update', $group);

        $validated = $request->validate([
            GroupMembers::FIELD_ROLE => GroupMembers::roleRules(required: true),
        ]);

        $members->changeRole($group, $user, $validated[GroupMembers::FIELD_ROLE]);

        return response()->json($group->load('users'));
    }

    public function destroy(Group $group, User $user): JsonResponse
    {
        $this->authorize('update', $group);

        $group->users()->detach($user->id);

        return response()->json(status: 204);
    }
}
