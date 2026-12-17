<?php

namespace App\Http\Controllers;

use OpenApi\Attributes as OA;

#[OA\Info(
    version: '1.0.0',
    title: 'CRM Ticketing API',
    description: "CRM core (users) + Ticketing module. Getting a token: POST /api/login, then 'Authorize' top right with 'Bearer <token>'.",
)]
#[OA\Server(url: '/api')]
#[OA\SecurityScheme(
    securityScheme: 'sanctum',
    type: 'http',
    scheme: 'bearer',
    bearerFormat: 'Sanctum personal access token',
)]
#[OA\Tag(name: 'Auth', description: 'Login and session')]
#[OA\Tag(name: 'Users', description: 'CRM core - users')]
#[OA\Tag(name: 'Events', description: 'Ticketing module - public browsing and event management')]
#[OA\Tag(name: 'Orders', description: 'Ticketing module - purchasing and order status')]
#[OA\Tag(name: 'Tickets', description: 'Ticketing module - barcode and door check-in')]
// Shared response shapes, referenced from every controller below as
// `ref: '#/components/schemas/...'` - defined once here so a resource's
// actual field list (UserResource, OrderResource, ...) only has to be kept
// in sync with its Swagger shape in one place, not at every call site.
#[OA\Schema(
    schema: 'User',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'name', type: 'string', example: 'Ana Anić'),
        new OA\Property(property: 'email', type: 'string', format: 'email', example: 'ana@example.com'),
        new OA\Property(property: 'role', type: 'string', enum: ['user', 'support', 'operator', 'master'], description: 'Plain CRM customers are "user" (the default) and have no access to any operator surface. See App\\Enums\\UserRole.'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
    ],
)]
#[OA\Schema(
    schema: 'PaginationLinks',
    type: 'object',
    properties: [
        new OA\Property(property: 'first', type: 'string', format: 'uri'),
        new OA\Property(property: 'last', type: 'string', format: 'uri'),
        new OA\Property(property: 'prev', type: 'string', format: 'uri', nullable: true),
        new OA\Property(property: 'next', type: 'string', format: 'uri', nullable: true),
    ],
)]
#[OA\Schema(
    schema: 'PaginationMeta',
    type: 'object',
    properties: [
        new OA\Property(property: 'current_page', type: 'integer', example: 1),
        new OA\Property(property: 'from', type: 'integer', nullable: true, example: 1),
        new OA\Property(property: 'last_page', type: 'integer', example: 3),
        new OA\Property(property: 'per_page', type: 'integer', example: 15),
        new OA\Property(property: 'to', type: 'integer', nullable: true, example: 15),
        new OA\Property(property: 'total', type: 'integer', example: 42),
    ],
)]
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
#[OA\Schema(
    schema: 'ValidationError',
    type: 'object',
    properties: [
        new OA\Property(property: 'message', type: 'string', example: 'The email field is required.'),
        new OA\Property(property: 'errors', type: 'object', example: ['email' => ['The email field is required.']], description: 'One key per field that failed validation, value is a list of messages for that field.'),
    ],
)]
#[OA\Schema(
    schema: 'ErrorMessage',
    type: 'object',
    properties: [new OA\Property(property: 'message', type: 'string')],
)]
abstract class Controller
{
    //
}
