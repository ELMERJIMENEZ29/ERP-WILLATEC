<?php

return [
    'enviar_correos' => env('CONTABILIDAD_ENVIAR_CORREOS', false),
    'cobranza_prueba' => env('COBRANZA_CORREO_PRUEBA'),
    'cheques_enviar_correos' => env('CONTABILIDAD_CHEQUES_ENVIAR_CORREOS', env('CONTABILIDAD_ENVIAR_CORREOS', false)),
    'cheques_cc' => env('CONTABILIDAD_CHEQUES_CC', ''),
    'cheques_destinatarios' => env('CONTABILIDAD_CHEQUES_DESTINATARIOS', ''),
    'cheques_dias' => env('CONTABILIDAD_CHEQUES_DIAS', '10,5,3,0'),
];
