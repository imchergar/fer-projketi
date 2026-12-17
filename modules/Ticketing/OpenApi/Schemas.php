<?php

namespace Modules\Ticketing\OpenApi;

use OpenApi\Attributes as OA;

/**
 * This module's Swagger tags and response shapes. They live here, not next
 * to the core's own (App\Http\Controllers\Controller), so the core carries
 * no description of data it doesn't know about.
 */
#[OA\Tag(name: 'Events', description: 'Ticketing module - public browsing and event management')]
#[OA\Tag(name: 'Orders', description: 'Ticketing module - purchasing and order status')]
#[OA\Tag(name: 'Tickets', description: 'Ticketing module - barcode and door check-in')]
#[OA\Schema(
    schema: 'Event',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'name', type: 'string', example: 'Stand-up Comedy Night: Zagreb'),
        new OA\Property(property: 'description', type: 'string', nullable: true),
        new OA\Property(property: 'starts_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'price', type: 'number', format: 'float', example: 18.00),
        new OA\Property(property: 'capacity', type: 'integer', example: 150),
        new OA\Property(property: 'tickets_sold', type: 'integer', example: 128),
        new OA\Property(property: 'available_tickets', type: 'integer', example: 22),
    ],
)]
#[OA\Schema(
    schema: 'Ticket',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 501),
        new OA\Property(property: 'code', type: 'string', example: 'STANDUPC-2026-V8XJBU62'),
    ],
)]
#[OA\Schema(
    schema: 'Payment',
    type: 'object',
    nullable: true,
    properties: [
        new OA\Property(property: 'transaction_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'method', type: 'string', example: 'visa'),
        new OA\Property(property: 'card_last4', type: 'string', example: '4242'),
        new OA\Property(property: 'amount', type: 'number', format: 'float', example: 36.00),
        new OA\Property(property: 'currency', type: 'string', example: 'EUR'),
        new OA\Property(property: 'signature', type: 'string', description: "HMAC-SHA256 signature over the gateway's response"),
        new OA\Property(property: 'verified', type: 'boolean', description: 'Result of the independent signature check'),
    ],
)]
#[OA\Schema(
    schema: 'Fiscalization',
    type: 'object',
    properties: [
        new OA\Property(property: 'status', type: 'string', enum: ['pending', 'in_progress', 'success', 'failed']),
        new OA\Property(property: 'attempts', type: 'integer', example: 1),
        new OA\Property(property: 'confirmation_number', type: 'string', nullable: true, example: 'OEIKCCZIA1'),
        new OA\Property(property: 'fiscalized_at', type: 'string', format: 'date-time', nullable: true),
    ],
)]
#[OA\Schema(
    schema: 'Buyer',
    type: 'object',
    nullable: true,
    description: 'Only present on orders placed without logging in (guest checkout).',
    properties: [
        new OA\Property(property: 'type', type: 'string', enum: ['individual', 'business']),
        new OA\Property(property: 'first_name', type: 'string'),
        new OA\Property(property: 'last_name', type: 'string'),
        new OA\Property(property: 'email', type: 'string', format: 'email'),
        new OA\Property(property: 'phone', type: 'string'),
        new OA\Property(property: 'address', type: 'string'),
        new OA\Property(property: 'company_name', type: 'string', nullable: true),
        new OA\Property(property: 'oib', type: 'string', nullable: true),
    ],
)]
#[OA\Schema(
    schema: 'Order',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 2),
        new OA\Property(property: 'event_id', type: 'integer', example: 1),
        new OA\Property(property: 'quantity', type: 'integer', example: 2),
        new OA\Property(property: 'total_price', type: 'number', format: 'float', example: 36.00),
        new OA\Property(property: 'status', type: 'string', enum: ['paid', 'cancelled']),
        new OA\Property(property: 'fiscalization', ref: '#/components/schemas/Fiscalization'),
        new OA\Property(property: 'payment', ref: '#/components/schemas/Payment'),
        new OA\Property(property: 'tickets', type: 'array', items: new OA\Items(ref: '#/components/schemas/Ticket')),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'guest_token', type: 'string', nullable: true, description: 'Only present on guest orders - the only way a guest can reopen this confirmation later (see GET /orders/{order}?guest_token=...).'),
        new OA\Property(property: 'buyer', ref: '#/components/schemas/Buyer'),
    ],
)]
final class Schemas {}
