<?php
/**
 * Database configuration.
 *
 * Override any of these with real environment variables in production
 * (e.g. set DB_HOST/DB_NAME/DB_USER/DB_PASS in your server or .env
 * loader of choice). Nothing here should be committed with real
 * credentials — these defaults are for local development only.
 */
return [
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '3306',
    'name' => getenv('DB_NAME') ?: 'mentor_pos',
    'user' => getenv('DB_USER') ?: 'root',
    'pass' => getenv('DB_PASS') ?: '',
];
