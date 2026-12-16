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
        tags: ['Korisnici'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'search', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Stranicirana lista korisnika', content: new OA\JsonContent(properties: [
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
        tags: ['Korisnici'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name', 'email', 'password'],
            properties: [
                new OA\Property(property: 'name', type: 'string', example: 'Ana Anić'),
                new OA\Property(property: 'email', type: 'string', format: 'email'),
                new OA\Property(property: 'password', type: 'string', format: 'password'),
            ],
        )),
        responses: [
            new OA\Response(response: 201, description: 'Korisnik kreiran', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/User')],
            )),
            new OA\Response(response: 422, description: 'Validacijska greška (npr. email već zauzet, lozinka preslaba)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
        ],
    )]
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

    #[OA\Get(
        path: '/users/{user}',
        tags: ['Korisnici'],
        security: [['sanctum' => []]],
        description: 'Profil: osnovni podaci jezgre + sve što dodaju uključeni moduli (npr. "ticketing" s narudžbama/ulaznicama).',
        parameters: [new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Profil korisnika + modul podaci', content: new OA\JsonContent(
                properties: [new OA\Property(
                    property: 'data',
                    allOf: [
                        new OA\Schema(ref: '#/components/schemas/User'),
                        new OA\Schema(properties: [
                            new OA\Property(
                                property: 'modules',
                                type: 'object',
                                description: 'Jedan ključ po instaliranom modulu koji obogaćuje profil - npr. "ticketing" => { orders: [...], tickets: [...] }. Jezgra ne zna unaprijed koji moduli postoje (vidi ProfileEnricherRegistry), pa je ovaj oblik namjerno otvoren.',
                                example: ['ticketing' => ['orders' => [], 'tickets' => []]],
                            ),
                        ]),
                    ],
                )],
            )),
            new OA\Response(response: 404, description: 'Nepostojeći korisnik', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
        ],
    )]
    public function show(User $user, ProfileEnricherRegistry $registry)
    {
        return response()->json([
            'data' => [
                ...(new UserResource($user))->resolve(),
                'modules' => $registry->enrichAll($user),
            ],
        ]);
    }

    #[OA\Put(
        path: '/users/{user}',
        tags: ['Korisnici'],
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(
            description: 'Sva polja opcionalna - šalje se samo ono što se mijenja.',
            properties: [
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'email', type: 'string', format: 'email'),
                new OA\Property(property: 'password', type: 'string', format: 'password', description: 'Ostavi prazno/izostavi da lozinka ostane nepromijenjena'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Korisnik ažuriran', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/User')],
            )),
            new OA\Response(response: 404, description: 'Nepostojeći korisnik', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
            new OA\Response(response: 422, description: 'Validacijska greška', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
        ],
    )]
    public function update(UpdateUserRequest $request, User $user)
    {
        $data = $request->safe()->only(['name', 'email']);

        if ($password = $request->validated('password')) {
            $data['password'] = Hash::make($password);
        }

        $user->update($data);

        return new UserResource($user);
    }

    #[OA\Delete(
        path: '/users/{user}',
        tags: ['Korisnici'],
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 204, description: 'Korisnik obrisan - prazno tijelo odgovora'),
            new OA\Response(response: 404, description: 'Nepostojeći korisnik', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
        ],
    )]
    public function destroy(User $user)
    {
        $user->delete();

        return response()->json(status: 204);
    }
}
