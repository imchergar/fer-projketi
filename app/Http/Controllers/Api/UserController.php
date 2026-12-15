<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Modules\ProfileEnricherRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Core CRM user management. This controller knows nothing about which
 * modules (if any) are installed - it only depends on the module-agnostic
 * ProfileEnricherRegistry to build the "profile" view.
 */
class UserController extends Controller
{
    public function index(Request $request)
    {
        $users = User::query()
            ->search($request->query('search'))
            ->orderBy('name')
            ->paginate($request->integer('per_page', 15));

        return UserResource::collection($users);
    }

    public function store(StoreUserRequest $request)
    {
        $user = User::create([
            ...$request->safe()->only(['name', 'email']),
            'password' => Hash::make($request->validated('password')),
        ]);

        return (new UserResource($user))
            ->response()
            ->setStatusCode(201);
    }

    public function show(User $user, ProfileEnricherRegistry $registry)
    {
        return response()->json([
            'data' => [
                ...(new UserResource($user))->resolve(),
                'modules' => $registry->enrichAll($user),
            ],
        ]);
    }

    public function update(UpdateUserRequest $request, User $user)
    {
        $data = $request->safe()->only(['name', 'email']);

        if ($password = $request->validated('password')) {
            $data['password'] = Hash::make($password);
        }

        $user->update($data);

        return new UserResource($user);
    }

    public function destroy(User $user)
    {
        $user->delete();

        return response()->json(status: 204);
    }
}
