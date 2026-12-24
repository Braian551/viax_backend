<?php
/**
 * Configuración de Google OAuth
 * 
 * Este archivo contiene las credenciales de Google OAuth
 * Proyecto Firebase: viax-81a5e
 * NO DEBE SER ACCESIBLE PÚBLICAMENTE
 */

return [
    // Cliente web usado como audiencia del token.
    'web' => [
        'client_id' => '879318355876-ii7g05sqsun2fijeqe9mik186a3fbisb.apps.googleusercontent.com',
        // No se requiere client_secret para verificación de id_token
    ],
    
    // Cliente Android heredado.
    'mobile' => [
        'client_id' => '879318355876-e3nakm38is93umdd2d1l7kph07ucioll.apps.googleusercontent.com',
        'project_id' => 'viax-81a5e',
    ],
    
    // Clientes Android asociados a los certificados de firma de com.viax.app.
    'android_client_ids' => [
        '879318355876-09fh7dq4nqu2m9g5s5vjkm1q763gckci.apps.googleusercontent.com', // Debug de la Mac
        '879318355876-3i0kutlui3r7oj9kil1o4jooa9dfhpf3.apps.googleusercontent.com',
        '879318355876-d1kb045o064fn91pj5l7jhet64kp0stg.apps.googleusercontent.com',
        '879318355876-h1388rjiv72j80efn4gheld0goqmvn2g.apps.googleusercontent.com',
        '879318355876-un9cifoga3vr277j0h4rn00e7rgshrg7.apps.googleusercontent.com',
    ],
    // Cliente iOS de com.viaxtechnology.viax, registrado en GoogleService-Info.plist.
    'ios_client_ids' => [
        '879318355876-ksi1l24blhgrv3ibnuj83m4cq50dj86j.apps.googleusercontent.com',
    ],
    // Direcciones de OAuth.
    'auth_uri' => 'https://accounts.google.com/o/oauth2/auth',
    'token_uri' => 'https://oauth2.googleapis.com/token',
    'cert_url' => 'https://www.googleapis.com/oauth2/v1/certs',
];
