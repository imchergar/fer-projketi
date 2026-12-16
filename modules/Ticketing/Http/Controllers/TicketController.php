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
        tags: ['Ulaznice'],
        description: 'Javno - isti princip kao i pravi ispisani barkod na papirnatoj ulaznici: tko ga drži (ili zna kod), može ga prikazati. Ne otkriva ništa osim onoga što bi i inače pisalo na karti.',
        parameters: [new OA\Parameter(name: 'code', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'STANDUPC-2026-000042')],
        responses: [
            new OA\Response(response: 200, description: 'SVG slika barkoda (Code128)'),
            new OA\Response(response: 404, description: 'Nepostojeća ulaznica'),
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
        tags: ['Ulaznice'],
        description: 'Provjera na ulazu (operater, ne kupac) - zato iza admin.basic, ne auth:sanctum. Jednokratno: druga provjera iste ulaznice vraća 409, ne ponovno 200.',
        parameters: [new OA\Parameter(name: 'code', in: 'path', required: true, schema: new OA\Schema(type: 'string'), example: 'STANDUPC-2026-000042')],
        responses: [
            new OA\Response(response: 200, description: 'Ulaznica uspješno skenirana (prvi put)'),
            new OA\Response(response: 409, description: 'Ulaznica je već skenirana ranije'),
            new OA\Response(response: 404, description: 'Nepostojeća ulaznica'),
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
