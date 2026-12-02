<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Surface
    |--------------------------------------------------------------------------
    |
    | The kind of surface a window is made with, fixed when the window is
    | created: 'opengl' (ext-opengl), 'vulkan' (ext-vulkan) or 'native'.
    |
    */

    'surface' => env('GLFW_SURFACE', 'opengl'),

];
