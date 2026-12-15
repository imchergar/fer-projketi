<?php

namespace Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ticketing\Http\Requests\StoreEventRequest;
use Modules\Ticketing\Http\Resources\EventResource;
use Modules\Ticketing\Models\Event;
use OpenApi\Attributes as OA;

class EventController extends Controller
{
    #[OA\Get(
        path: '/events',
        tags: ['Događaji'],
        description: 'Javno - ne traži prijavu (vidi modules/Ticketing/routes/api.php).',
        responses: [new OA\Response(response: 200, description: 'Stranicirana lista događaja')],
    )]
    public function index()
    {
        return EventResource::collection(
            Event::query()->orderBy('starts_at')->paginate(15)
        );
    }

    #[OA\Post(
        path: '/events',
        tags: ['Događaji'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name', 'starts_at', 'price', 'capacity'],
            properties: [
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'starts_at', type: 'string', format: 'date-time'),
                new OA\Property(property: 'price', type: 'number', format: 'float'),
                new OA\Property(property: 'capacity', type: 'integer'),
            ],
        )),
        responses: [new OA\Response(response: 201, description: 'Događaj kreiran')],
    )]
    public function store(StoreEventRequest $request)
    {
        $event = Event::create($request->validated());

        return (new EventResource($event))->response()->setStatusCode(201);
    }

    #[OA\Get(
        path: '/events/{event}',
        tags: ['Događaji'],
        description: 'Javno - ne traži prijavu.',
        parameters: [new OA\Parameter(name: 'event', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Detalji događaja')],
    )]
    public function show(Event $event)
    {
        return new EventResource($event);
    }
}
