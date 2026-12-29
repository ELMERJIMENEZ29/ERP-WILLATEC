<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'cobranza' => [
            'transport' => 'smtp',
            'scheme' => env('COBRANZA_MAIL_SCHEME', env('MAIL_SCHEME')),
            'host' => env('COBRANZA_MAIL_HOST', env('MAIL_HOST', '127.0.0.1')),
            'port' => env('COBRANZA_MAIL_PORT', env('MAIL_PORT', 587)),
            'username' => env('COBRANZA_MAIL_USERNAME', 'cobranza@willatec.com'),
            'password' => env('COBRANZA_MAIL_PASSWORD'),
            'timeout' => 30,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
            'from' => [
                'address' => env('COBRANZA_MAIL_FROM_ADDRESS', env('COBRANZA_MAIL_USERNAME', 'cobranza@willatec.com')),
                'name' => env('COBRANZA_MAIL_FROM_NAME', 'Cobranza - Willatec S.A.C.'),
            ],
        ],

        'hosting' => [
            'transport' => env('HOSTING_MAIL_MAILER', 'smtp'),
            'scheme' => env('HOSTING_MAIL_SCHEME'),
            'url' => env('HOSTING_MAIL_URL'),
            'host' => env('HOSTING_MAIL_HOST', env('MAIL_HOST', '127.0.0.1')),
            'port' => env('HOSTING_MAIL_PORT', env('MAIL_PORT', 2525)),
            'username' => env('HOSTING_MAIL_USERNAME'),
            'password' => env('HOSTING_MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('HOSTING_MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],

    'hosting_mailer' => env('HOSTING_MAILER', 'hosting'),

    'hosting_from' => [
        'address' => env('HOSTING_MAIL_FROM_ADDRESS', env('MAIL_FROM_ADDRESS', 'hello@example.com')),
        'name' => env('HOSTING_MAIL_FROM_NAME', 'HOSTING - WILLATEC S.A.C'),
    ],

    'hosting_alert_internal_recipient' => env('HOSTING_ALERT_INTERNAL_RECIPIENT', 'luis.lopez@willatec.com'),
    'hosting_support_email' => env('HOSTING_SUPPORT_EMAIL', 'ventas@willatec.com'),

];
