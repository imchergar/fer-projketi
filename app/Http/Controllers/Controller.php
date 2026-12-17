<?php

namespace App\Http\Controllers;

use OpenApi\Attributes as OA;

#[OA\Info(
    version: '1.0.0',
    title: 'CRM API',
    description: "CRM core (users) plus whatever the installed modules add. Getting a token: POST /api/login, then 'Authorize' top right with 'Bearer <token>'.",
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
// Shared response shapes, referenced from every controller below as
// `ref: '#/components/schemas/...'` - defined once here so a resource's
// actual field list (e.g. UserResource) only has to be kept in sync with
// its Swagger shape in one place. Modules define their own shapes.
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
