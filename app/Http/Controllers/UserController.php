<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use App\Models\User;

class UserController extends Controller
{
    // ---------------------------------------------------------------------
    // GET ALL USERS (administrators; legacy clients during the transition)
    // ---------------------------------------------------------------------
    public function index()
    {
        $users = User::with('lemplacement', 'pointage')->get()
            ->map(fn ($u) => $this->present($u));

        return response()->json($users);
    }

    // ---------------------------------------------------------------------
    // LOGIN SCREEN DIRECTORY: names only (no assignments, no roles)
    // ---------------------------------------------------------------------
    public function directory()
    {
        return response()->json(
            User::orderBy('usr_nom')->get(['usr_no', 'usr_nom'])
                ->map(fn ($u) => ['usr_no' => (int) $u->usr_no, 'usr_nom' => $u->usr_nom])
        );
    }

    // Names of administrator accounts only, for the back-office login
    // dropdown. Same exposure as directory(): number and name, nothing else.
    public function admins()
    {
        return response()->json(
            User::where('usr_role', User::ROLE_ADMIN)->orderBy('usr_nom')->get(['usr_no', 'usr_nom'])
                ->map(fn ($u) => ['usr_no' => (int) $u->usr_no, 'usr_nom' => $u->usr_nom])
        );
    }

    // ---------------------------------------------------------------------
    // THE AUTHENTICATED EMPLOYEE (current emplacement / round)
    // ---------------------------------------------------------------------
    public function me(Request $request)
    {
        $user = $this->actor($request);
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'code' => 'token_required',
                'message' => 'Authentication required.',
            ], 401);
        }
        return response()->json($this->present($user->load('lemplacement', 'pointage')));
    }

    // ---------------------------------------------------------------------
    // REGISTER USER (administrators)
    // ---------------------------------------------------------------------
    public function register(Request $request)
    {
        $request->validate([
            'usr_nom'  => 'required|string',
            'usr_pas'  => 'required|string',
            'usr_pntg' => 'nullable|integer',
            'usr_lemp' => 'nullable|integer',
            'usr_role' => ['nullable', Rule::in(User::ROLES)],
        ]);

        $user = User::create([
            'usr_nom'  => $request->usr_nom,
            'usr_pas'  => Hash::make($request->usr_pas),
            'usr_pntg' => $request->usr_pntg,
            'usr_lemp' => $request->usr_lemp,
        ]);
        // Only an authenticated administrator can grant a role (never the
        // shared key alone).
        if ($request->filled('usr_role') && $this->actorIsAdmin($request)) {
            $user->usr_role = $request->usr_role;
            $user->save();
        }

        return response()->json([
            'message' => 'User registered successfully',
            'user'    => $this->present($user->fresh()),
        ]);
    }


    // ---------------------------------------------------------------------
    // LOGIN
    // ---------------------------------------------------------------------
    // Clients that send `device_name` (current mobile and Windows apps)
    // receive a personal token: Authorization: Bearer <token>. Older clients
    // do not send it and get the same answer as before, without a token.
    public function login(Request $request)
    {
        $request->validate([
            'usr_nom' => 'required|string',
            'usr_pas' => 'required|string',
            'device_name' => 'nullable|string|max:100',
        ]);

        $user = User::where('usr_nom', $request->usr_nom)->first();

        if (!$user || !Hash::check($request->usr_pas, $user->usr_pas)) {
            return response()->json(['message' => 'Invalid credentials', 'code' => 'invalid_credentials'], 401);
        }

        $answer = [
            'usr_no'   => $user->usr_no,
            'usr_nom'  => $user->usr_nom,
            'usr_pntg' => $user->usr_pntg,
            'usr_lemp' => $user->usr_lemp,
        ];

        if ($request->filled('device_name')) {
            $device = $request->device_name;
            // One active token per employee and device.
            $user->tokens()->where('name', $device)->delete();
            $expiration = config('sanctum.expiration');
            $token = $user->createToken($device, [$user->isAdmin() ? 'admin' : 'employee'],
                $expiration ? now()->addMinutes((int) $expiration) : null);
            $user->load('lemplacement', 'pointage');
            $answer += [
                'usr_role' => $user->usr_role ?? User::ROLE_EMPLOYEE,
                'usr_pntg_nom' => optional($user->pointage)->pntg_nom,
                'usr_lemp_nom' => optional($user->lemplacement)->lemp_nom,
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            ];
        }

        return response()->json($answer);
    }


    // ---------------------------------------------------------------------
    // LOGOUT: revokes the token used for this request
    // ---------------------------------------------------------------------
    public function logout(Request $request)
    {
        $token = $this->actor($request)?->currentAccessToken();
        if ($token instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $token->delete();
        }
        return response()->json(['message' => 'Logged out successfully']);
    }


    // ---------------------------------------------------------------------
    // UPDATE USER (administrators)
    // ---------------------------------------------------------------------
    public function updateuser(Request $request)
    {
        $request->validate([
            'usr_no'   => 'required|integer',
            'usr_nom'  => 'required|string',
            'usr_pas'  => 'nullable|string|min:3',
            'usr_pntg' => 'nullable|integer',
            'usr_lemp' => 'nullable|integer',
            'usr_role' => ['nullable', Rule::in(User::ROLES)],
        ]);

        $user = User::find($request->usr_no);

        if (!$user) {
            return response()->json([
                'message' => 'User not found'
            ], 404);
        }

        $user->usr_nom  = $request->usr_nom;

        $passwordChanged = false;
        if (!empty($request->usr_pas)) {
            // Only hash if password is provided
            $user->usr_pas = Hash::make($request->usr_pas);
            $passwordChanged = true;
        }
        // If empty: keep old password (no change)

        $user->usr_pntg = $request->usr_pntg;
        $user->usr_lemp = $request->usr_lemp;

        $roleChanged = false;
        if ($request->filled('usr_role') && $this->actorIsAdmin($request) && $request->usr_role !== $user->usr_role) {
            // Never demote the last administrator: nobody could log in to
            // the Windows back office any more.
            if ($user->isAdmin() && User::where('usr_role', User::ROLE_ADMIN)->count() <= 1) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'last_admin',
                    'message' => 'This is the last administrator. Nothing was changed.',
                ], 409);
            }
            $user->usr_role = $request->usr_role;
            $roleChanged = true;
        }

        $user->save();

        if ($passwordChanged || $roleChanged) {
            // Sessions opened with the old password / role end now.
            $user->tokens()->delete();
        }

        return response()->json([
            'message' => 'User updated successfully',
            'user'    => $this->present($user->fresh()->load('lemplacement', 'pointage')),
        ]);
    }

    // ---------------------------------------------------------------------
    // DELETE USER (administrators)
    // ---------------------------------------------------------------------
    // Refused (nothing deleted) when:
    //  - it is the administrator's own account (409 self_delete),
    //  - it is the last administrator (409 last_admin),
    //  - the employee still has inventory lines or QR records (409 in_use):
    //    gestqr cascades on users, so deleting would silently erase them.
    // Otherwise the user's tokens are revoked and the row is deleted.
    public function destroy(Request $request, $usr_no)
    {
        $user = User::find($usr_no);
        if (!$user) {
            return response()->json(['message' => 'User not found'], 404);
        }

        $actor = $this->actor($request);
        if ($actor && (int) $actor->getKey() === (int) $user->getKey()) {
            return response()->json([
                'status' => 'error',
                'code' => 'self_delete',
                'message' => 'You cannot delete your own account. Nothing was deleted.',
            ], 409);
        }

        if ($user->isAdmin() && User::where('usr_role', User::ROLE_ADMIN)->count() <= 1) {
            return response()->json([
                'status' => 'error',
                'code' => 'last_admin',
                'message' => 'This is the last administrator. Nothing was deleted.',
            ], 409);
        }

        if ($inUse = $this->refusalIfInUse('user', ['invontaie' => 'inv_usr_no', 'gestqr' => 'gqr_usr_no'], $user->getKey())) {
            return $inUse;
        }

        $user->tokens()->delete();
        $user->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'User deleted successfully',
        ]);
    }

    private function present(User $u): array
    {
        return [
            'usr_no'       => $u->usr_no,
            'usr_nom'      => $u->usr_nom,
            'usr_pntg'     => $u->usr_pntg,
            'usr_pntg_nom' => optional($u->pointage)->pntg_nom,
            'usr_lemp'     => $u->usr_lemp,
            'usr_lemp_nom' => optional($u->lemplacement)->lemp_nom,
            'usr_role'     => $u->usr_role ?? User::ROLE_EMPLOYEE,
        ];
    }
}
