<?php

return [

    'enabled' => env('PDF_IMAGE_OPTIMIZATION', true),

    'products' => [
        'max_width' => 180,
        'max_height' => 180,
        'jpeg_quality' => 85,
        'png_compression' => 9,
    ],

    'limits' => [
        'max_input_bytes' => 15 * 1024 * 1024,
        'max_pixels' => 16_000_000,
    ],

];