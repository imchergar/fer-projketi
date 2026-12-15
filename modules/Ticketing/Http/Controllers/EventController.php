<?php

namespace Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ticketing\Http\Requests\StoreEventRequest;
use Modules\Ticketing\Http\Resources\EventResource;
use Modules\Ticketing\Models\Event;

class EventController extends Controller
{
    public function index()
    {
        return EventResource::collection(
            Event::query()->orderBy('starts_at')->paginate(15)
        );
    }

    public function store(StoreEventRequest $request)
    {
        $event = Event::create($request->validated());

        return (new EventResource($event))->response()->setStatusCode(201);
    }

    public function show(Event $event)
    {
        return new EventResource($event);
    }
}
