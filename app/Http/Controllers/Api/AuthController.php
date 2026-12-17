<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class AuthController extends Controller
{
    #[OA\Post(
        path: '/register',
        tags: ['Auth'],
        description: 'Self-registration (e.g. from the checkout page) - different from POST /users, which is a login-protected CRM-operator action for manually adding a user.',
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name', 'email', 'password'],
            properties: [
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'email', type: 'string', format: 'email'),
                new OA\Property(property: 'password', type: 'string', format: 'password', minLength: 8),
            ],
        )),
        responses: [
            new OA\Response(response: 201, description: 'Account created, logged in immediately (token)', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', properties: [
                    new OA\Property(property: 'user', ref: '#/components/schemas/User'),
                    new OA\Property(property: 'token', type: 'string', description: 'Sanctum Bearer token for subsequent calls', example: '1|aBcDeFgH...'),
                ], type: 'object')],
            )),
            new OA\Response(response: 422, description: 'Validation error (e.g. email already taken)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
        ],
    )]
    public function register(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
        ]);

        $token = $user->createToken('api')->plainTextToken;

        return response()->json([
            'data' => ['user' => new UserResource($user), 'token' => $token],
        ], 201);
    }

    #[OA\Post(
        path: '/login',
        tags: ['Auth'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['email', 'password'],
            properties: [
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'you@example.com'),
                new OA\Property(property: 'password', type: 'string', format: 'password', example: 'your-password'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Token for Bearer authorization', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', properties: [
                    new OA\Property(property: 'user', ref: '#/components/schemas/User'),
                    new OA\Property(property: 'token', type: 'string', example: '1|aBcDeFgH...'),
                ], type: 'object')],
            )),
            new OA\Response(response: 422, description: 'Incorrect login credentials', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
        ],
    )]
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages([
                'email' => ['Pogrešni podaci za prijavu.'],
            ]);
        }

        /** @var User $user */
        $user = Auth::user();
        $token = $user->createToken('api')->plainTextToken;

        return response()->json([
            'data' => [
                'user' => new UserResource($user),
                'token' => $token,
            ],
        ]);
    }

    #[OA\Post(path: '/logout', tags: ['Auth'], security: [['sanctum' => []]], responses: [
        new OA\Response(response: 200, description: 'Logged out - the current token is revoked', content: new OA\JsonContent(
            properties: [new OA\Property(property: 'message', type: 'string', example: 'Odjavljen.')],
        )),
        new OA\Response(response: 401, description: 'Not logged in', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
    ])]
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Odjavljen.']);
    }

    #[OA\Get(path: '/me', tags: ['Auth'], security: [['sanctum' => []]], responses: [
        new OA\Response(response: 200, description: 'The currently logged-in user', content: new OA\JsonContent(
            properties: [new OA\Property(property: 'data', ref: '#/components/schemas/User')],
        )),
        new OA\Response(response: 401, description: 'Not logged in', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
    ])]
    public function me(Request $request)
    {
        return new UserResource($request->user());
    }
}
