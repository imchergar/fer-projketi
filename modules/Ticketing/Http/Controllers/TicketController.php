<?php

namespace Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Ticketing\Models\Ticket;
use OpenApi\Attributes as OA;
use Picqer\Barcode\BarcodeGeneratorSVG;

class TicketController extends Controller
{
    #[OA\Get(
        path: '/tickets/{code}/barcode',
        tags: ['Tickets'],
        description: "Public - same principle as a real printed ticket's barcode: whoever holds it (or knows the code) can display it. Reveals nothing beyond what would normally be printed on the ticket.",
        parameters: [new OA\Parameter(name: 'code', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'STANDUPC-2026-000042')],
        responses: [
            new OA\Response(response: 200, description: 'SVG barcode image (Code128)', content: new OA\MediaType(mediaType: 'image/svg+xml', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new OA\Response(response: 404, description: 'No such ticket', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
        ],
    )]
    public function barcode(Ticket $ticket)
    {
        $svg = (new BarcodeGeneratorSVG)->getBarcode(
            $ticket->code,
            BarcodeGeneratorSVG::TYPE_CODE_128,
            widthFactor: 2,
            height: 60,
        );

        return response($svg, 200)->header('Content-Type', 'image/svg+xml');
    }

    #[OA\Post(
        path: '/tickets/{code}/scan',
        tags: ['Tickets'],
        description: 'Door check-in (operator, not the customer) - hence behind admin.basic, not auth:sanctum. One-time: a second check of the same ticket returns 409, not another 200.',
        parameters: [new OA\Parameter(name: 'code', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'STANDUPC-2026-000042')],
        responses: [
            new OA\Response(response: 200, description: 'Ticket successfully scanned (first time) - scanned_at is set', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'status', type: 'string', example: 'scanned'),
                new OA\Property(property: 'message', type: 'string', example: 'Ulaznica uspješno skenirana. Dobrodošli!'),
                new OA\Property(property: 'ticket', type: 'object', properties: [
                    new OA\Property(property: 'code', type: 'string', example: 'STANDUPC-2026-V8XJBU62'),
                    new OA\Property(property: 'event', type: 'string', example: 'Stand-up Comedy Night: Zagreb'),
                    new OA\Property(property: 'scanned_at', type: 'string', format: 'date-time'),
                ]),
            ])),
            new OA\Response(response: 409, description: 'Ticket was already scanned earlier - rejected, not another 200', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'status', type: 'string', example: 'already_scanned'),
                new OA\Property(property: 'message', type: 'string', example: 'Ulaznica je već skenirana 15.12.2026. 20:03.'),
                new OA\Property(property: 'scanned_at', type: 'string', format: 'date-time'),
            ])),
            new OA\Response(response: 404, description: 'No such ticket', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
        ],
    )]
    public function scan(Ticket $ticket): JsonResponse
    {
        if ($ticket->isScanned()) {
            return response()->json([
                'status' => 'already_scanned',
                'message' => 'Ulaznica je već skenirana '.$ticket->scanned_at->format('d.m.Y. H:i').'.',
                'scanned_at' => $ticket->scanned_at,
            ], 409);
        }

        $ticket->update(['scanned_at' => now()]);

        return response()->json([
            'status' => 'scanned',
            'message' => 'Ulaznica uspješno skenirana. Dobrodošli!',
            'ticket' => [
                'code' => $ticket->code,
                'event' => $ticket->event->name,
                'scanned_at' => $ticket->scanned_at,
            ],
        ], 200);
    }
}
