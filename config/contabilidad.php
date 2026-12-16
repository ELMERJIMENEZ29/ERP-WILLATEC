<?php

return [
    'enviar_correos' => env('CONTABILIDAD_ENVIAR_CORREOS', false),
    'cheques_destinatarios' => env('CONTABILIDAD_CHEQUES_DESTINATARIOS', ''),
    'cheques_dias' => env('CONTABILIDAD_CHEQUES_DIAS', '10,5,3,0'),
];
