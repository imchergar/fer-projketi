<?php

namespace Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ticketing\Http\Resources\EventResource;
use Modules\Ticketing\Models\Event;
use OpenApi\Attributes as OA;

class EventController extends Controller
{
    #[OA\Get(
        path: '/events',
        tags: ['Events'],
        description: 'Public - no login required (see modules/Ticketing/routes/api.php).',
        responses: [new OA\Response(response: 200, description: 'Paginated list of events, ordered by start date', content: new OA\JsonContent(properties: [
            new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Event')),
            new OA\Property(property: 'links', ref: '#/components/schemas/PaginationLinks'),
            new OA\Property(property: 'meta', ref: '#/components/schemas/PaginationMeta'),
        ]))],
    )]
    public function index()
    {
        return EventResource::collection(
            Event::query()->orderBy('starts_at')->paginate(15)
        );
    }

    #[OA\Get(
        path: '/events/{event}',
        tags: ['Events'],
        description: 'Public - no login required.',
        parameters: [new OA\Parameter(name: 'event', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Event details', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/Event')],
            )),
            new OA\Response(response: 404, description: 'No such event', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
        ],
    )]
    public function show(Event $event)
    {
        return new EventResource($event);
    }
}
