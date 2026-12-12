<?php

return [

    /*
    |--------------------------------------------------------------------------
    | X-Cipi-Runtime header
    |--------------------------------------------------------------------------
    |
    | Every response says where it ran: "server; host=…; release=…" or
    | "lambda; function=cipi-shop-web; version=7; instance=…; cold=yes".
    | It names the server's host: turn it off outside a demo.
    |
    */

    'runtime_header' => (bool) env('DEMO_RUNTIME_HEADER', true),

    /*
    |--------------------------------------------------------------------------
    | Lab
    |--------------------------------------------------------------------------
    |
    | /lab/timeout sleeps on purpose, to show API Gateway's 28-second limit.
    | Each call holds one instance of the function: keep the routes off in
    | production (DEMO_LAB=false).
    |
    */

    'lab' => (bool) env('DEMO_LAB', true),

];
