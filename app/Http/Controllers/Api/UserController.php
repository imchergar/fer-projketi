<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Modules\ProfileEnricherRegistry;
use App\Modules\UserDeletionGuardRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use OpenApi\Attributes as OA;

/**
 * Core CRM user management. This controller knows nothing about which
 * modules (if any) are installed - it only depends on the module-agnostic
 * ProfileEnricherRegistry to build the "profile" view.
 */
class UserController extends Controller
{
    #[OA\Get(
        path: '/users',
        tags: ['Users'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'search', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Paginated list of users', content: new OA\JsonContent(properties: [
            new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/User')),
            new OA\Property(property: 'links', ref: '#/components/schemas/PaginationLinks'),
            new OA\Property(property: 'meta', ref: '#/components/schemas/PaginationMeta'),
        ]))],
    )]
    public function index(Request $request)
    {
        $users = User::query()
            ->search($request->query('search'))
            ->orderBy('name')
            ->paginate($request->integer('per_page', 15));

        return UserResource::collection($users);
    }

    #[OA\Post(
        path: '/users',
        tags: ['Users'],
        security: [['sanctum' => []]],
        description: 'Master-only (see App\\Enums\\UserRole) - different from POST /register, which is public self-registration and never accepts/sets a role. name/email/password are the only required fields; role is optional and defaults to "user" when omitted.',
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name', 'email', 'password'],
            properties: [
                new OA\Property(property: 'name', type: 'string', example: 'Ana Anić'),
                new OA\Property(property: 'email', type: 'string', format: 'email'),
                new OA\Property(property: 'password', type: 'string', format: 'password'),
                new OA\Property(property: 'role', type: 'string', enum: ['user', 'support', 'operator', 'master'], default: 'user'),
            ],
        )),
        responses: [
            new OA\Response(response: 201, description: 'User created', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/User')],
            )),
            new OA\Response(response: 403, description: 'The logged-in user is not a master', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
            new OA\Response(response: 422, description: 'Validation error (e.g. email already taken, password too weak)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
        ],
    )]
    public function store(StoreUserRequest $request)
    {
        $user = User::create([
            ...$request->safe()->only(['name', 'email']),
            'password' => Hash::make($request->validated('password')),
            'role' => $request->validated('role') ?? UserRole::User,
        ]);

        return (new UserResource($user))
            ->response()
            ->setStatusCode(201);
    }

    #[OA\Get(
        path: '/users/{user}',
        tags: ['Users'],
        security: [['sanctum' => []]],
        description: "Profile: core's basic data + everything the enabled modules add (one key per module). Anyone may view their own profile; viewing someone else's requires role \"support\" or above.",
        parameters: [new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'User profile + module data', content: new OA\JsonContent(
                properties: [new OA\Property(
                    property: 'data',
                    allOf: [
                        new OA\Schema(ref: '#/components/schemas/User'),
                        new OA\Schema(properties: [
                            new OA\Property(
                                property: 'modules',
                                type: 'object',
                                description: 'One key per installed module that enriches the profile. The core has no advance knowledge of which modules exist (see ProfileEnricherRegistry), so this shape is deliberately open-ended.',
                                example: ['booking' => ['reservations' => []]],
                            ),
                        ]),
                    ],
                )],
            )),
            new OA\Response(response: 403, description: "Viewing someone else's profile without role \"support\" or above", content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
            new OA\Response(response: 404, description: 'No such user', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
        ],
    )]
    public function show(Request $request, User $user, ProfileEnricherRegistry $registry)
    {
        // Anyone may look at their own profile (that's just "my account"),
        // but browsing someone else's - name, email, every module's data
        // about them - is the same operator-level action as the Users
        // list, so it needs the same minimum role.
        if ($request->user()->id !== $user->id && ! $request->user()->hasRole(UserRole::Support)) {
            return response()->json(['message' => 'Samo možete pogledati vlastiti profil.'], 403);
        }

        return response()->json([
            'data' => [
                ...(new UserResource($user))->resolve(),
                'modules' => $registry->enrichAll($user),
            ],
        ]);
    }

    #[OA\Put(
        path: '/users/{user}',
        tags: ['Users'],
        security: [['sanctum' => []]],
        description: 'Anyone may edit their own account; editing someone else\'s is Master-only.',
        parameters: [new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(
            description: 'All fields optional - only send what\'s changing. Changing "role" is Master-only regardless of who owns the account being edited.',
            properties: [
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'email', type: 'string', format: 'email'),
                new OA\Property(property: 'password', type: 'string', format: 'password', description: 'Leave blank/omit to keep the current password'),
                new OA\Property(property: 'role', type: 'string', enum: ['user', 'support', 'operator', 'master']),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'User updated', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/User')],
            )),
            new OA\Response(response: 403, description: 'A non-master attempted to edit someone else, or to change "role"', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
            new OA\Response(response: 404, description: 'No such user', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
            new OA\Response(response: 409, description: 'Attempted to remove the master role from the last master user in the system', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
        ],
    )]
    public function update(UpdateUserRequest $request, User $user)
    {
        // This can set an email and a password, so editing someone else is
        // a full account takeover - Master-only, same as creating one.
        if ($request->user()->id !== $user->id && ! $request->user()->hasRole(UserRole::Master)) {
            return response()->json(['message' => 'Samo možete uređivati vlastiti profil.'], 403);
        }

        if ($request->has('role') && ! $request->user()->hasRole(UserRole::Master)) {
            return response()->json(['message' => 'Samo master korisnici mogu mijenjati ulogu.'], 403);
        }

        $data = $request->safe()->only(['name', 'email']);

        if ($request->has('role')) {
            $newRole = $request->validated('role') ?? UserRole::User->value;

            if ($this->isLastMaster($user) && $newRole !== UserRole::Master->value) {
                return response()->json([
                    'message' => 'Ovo je zadnji master korisnik u sustavu - uklanjanje uloge bi ostavilo CRM bez ikoga tko može kreirati ili promicati korisnike.',
                ], 409);
            }

            $data['role'] = $newRole;
        }

        if ($password = $request->validated('password')) {
            $data['password'] = Hash::make($password);
        }

        $user->update($data);

        return new UserResource($user);
    }

    #[OA\Delete(
        path: '/users/{user}',
        tags: ['Users'],
        security: [['sanctum' => []]],
        description: 'Master-only (see App\\Enums\\UserRole) - same reason as creation: deleting a user is sensitive enough that it must be restricted, not available to any logged-in account. Soft delete: the row and everything a module recorded against it are kept, just no longer reachable through the API - see App\\Modules\\UserDeletionGuardRegistry.',
        parameters: [new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 204, description: 'User soft-deleted - empty response body'),
            new OA\Response(response: 403, description: 'The logged-in user is not a master', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
            new OA\Response(response: 404, description: 'No such user', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
            new OA\Response(response: 409, description: 'Attempted to delete the last master user in the system, or a module objected (e.g. it holds records that must be retained)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
        ],
    )]
    public function destroy(User $user, UserDeletionGuardRegistry $registry)
    {
        if ($this->isLastMaster($user)) {
            return response()->json([
                'message' => 'Ovo je zadnji master korisnik u sustavu - brisanje bi ostavilo CRM bez ikoga tko može kreirati ili promicati korisnike.',
            ], 409);
        }

        // "Does any module object?" - the core has no idea which
        // modules exist, it only knows this registry. A module
        // that objects doesn't get to half-delete or archive anything
        // itself here; it just says no, and the user keeps existing
        // (soft-deleted or not) exactly as it already was.
        if ($reason = $registry->firstObjection($user)) {
            return response()->json(['message' => $reason], 409);
        }

        $user->delete();

        return response()->json(status: 204);
    }

    /**
     * True when $user is a Master and no other Master account exists -
     * deleting them, or taking their role away, would leave the CRM with
     * no one able to create or promote anyone back to Master (the only
     * role that can). There is deliberately no "break glass" recovery
     * path for that short of a direct database edit, so this is checked
     * before the action happens rather than documented as an accepted risk.
     */
    private function isLastMaster(User $user): bool
    {
        return $user->role === UserRole::Master
            && User::where('role', UserRole::Master)->where('id', '!=', $user->id)->doesntExist();
    }
}
