<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Platform Domain
    |--------------------------------------------------------------------------
    |
    | Base domain for tenant subdomains. The creation wizard suggests
    | "{tenant id}.{domain}" as each new tenant's platform subdomain.
    |
    */

    'domain' => env('PLATFORM_DOMAIN', 'blogs.test'),

    /*
    |--------------------------------------------------------------------------
    | Custom Domain DNS
    |--------------------------------------------------------------------------
    |
    | Records a tenant must create before a custom domain resolves to the
    | platform. When no CNAME target is configured, the platform domain is
    | shown. The A record is only shown when an address is configured.
    |
    */

    'dns' => [
        'cname_target' => env('PLATFORM_DNS_CNAME_TARGET'),
        'a_record' => env('PLATFORM_DNS_A_RECORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reserved Names
    |--------------------------------------------------------------------------
    |
    | Never accepted as a tenant ID, nor as a subdomain label directly under
    | the platform domain or a central domain.
    |
    */

    'reserved_names' => [
        'about', 'account', 'accounts', 'admin', 'administrator', 'api', 'app', 'assets', 'auth',
        'billing', 'blog', 'cdn', 'central', 'dashboard', 'dev', 'docs', 'email', 'ftp', 'help',
        'impersonate', 'imap', 'login', 'logout', 'mail', 'media', 'ns1', 'ns2', 'oauth',
        'password', 'platform', 'pop', 'register', 'root', 'settings', 'signup', 'smtp',
        'staging', 'static', 'status', 'storage', 'support', 'system', 'tenancy', 'tenant',
        'tenants', 'test', 'webmail', 'www',
    ],

];
