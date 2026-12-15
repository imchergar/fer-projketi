<?php

namespace App\Http\Controllers;

use OpenApi\Attributes as OA;

#[OA\Info(
    version: '1.0.0',
    title: 'CRM Ticketing API',
    description: "Jezgra CRM-a (korisnici) + modul Ulaznice. Dobivanje tokena: POST /api/login, pa 'Authorize' gore desno s 'Bearer <token>'.",
)]
#[OA\Server(url: '/api')]
#[OA\SecurityScheme(
    securityScheme: 'sanctum',
    type: 'http',
    scheme: 'bearer',
    bearerFormat: 'Sanctum personal access token',
)]
#[OA\Tag(name: 'Auth', description: 'Prijava i sesija')]
#[OA\Tag(name: 'Korisnici', description: 'Jezgra CRM-a - korisnici')]
#[OA\Tag(name: 'Događaji', description: 'Modul Ulaznice - javni pregled i upravljanje događajima')]
#[OA\Tag(name: 'Narudžbe', description: 'Modul Ulaznice - kupnja i status narudžbi')]
abstract class Controller
{
    //
}
