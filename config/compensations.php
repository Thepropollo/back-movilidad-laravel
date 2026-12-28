<?php

return [
    // Jornada ordinaria L-V. Hora de inicio/fin y fin de la franja de madrugada (100 %).
    'jornada' => [
        'inicio' => env('COMPENSATION_JORNADA_INICIO', '08:00:00'),
        'fin' => env('COMPENSATION_JORNADA_FIN', '17:00:00'),
        'madrugada_fin' => env('COMPENSATION_MADRUGADA_FIN', '06:00:00'),
    ],

    // Feriados nacionales (Y-m-d). Vacío hasta cargar el calendario: en feriado se paga 100 % las 24 h.
    'feriados' => [],
];
