<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Lobby-Chat-Mitschnitt des Game-Servers (JSON Lines), siehe
    // Admin\LogsController::lobbyChat().
    'lobby_chat_log' => env('LOBBY_CHAT_LOG', base_path('../images/avatars/game/chatlog/lobby-chat.log')),
    // file = alter Mitschnitt (JSON Lines), db = lobby_chat_log (Game-Server ab VM-Umzug 12/2026)
    'lobby_chat_source' => env('LOBBY_CHAT_SOURCE', 'file'),

    // Über das Backend gesendete Global Notices (JSON Lines). Der Game-Server
    // schreibt Broadcasts nicht ins Chat-Log, deshalb mischt lobbyChat() sie
    // aus dieser Datei dazu.
    'global_notice_log' => env('GLOBAL_NOTICE_LOG', storage_path('app/global-notices.log')),

    // Lokale GeoIP-Datenbank (DB-IP City Lite, CC BY 4.0), aktualisiert
    // monatlich per `php artisan geoip:update`.
    'geoip' => [
        'path' => env('GEOIP_DB_PATH', storage_path('app/geoip/dbip-city-lite.mmdb')),
    ],

    // ipapi.is: IP → private / VPN / Proxy / Tor / Hosting für die
    // Collusion-Ansichten, siehe App\Services\IpReputationService. Ohne Key
    // liefert ipapi.is keine Erkennungs-Flags → IPs bleiben "unbekannt".
    'ipapi' => [
        'key'         => env('IPAPI_IS_KEY', ''),
        'daily_limit' => (int) env('IPAPI_IS_DAILY_LIMIT', 950),
    ],

    // Webclient-Proxy (/pthlive): alle Browser-Clients und admin-bot erscheinen
    // am Game-Server mit der IP der Webserver-VM. Diese IPs gelten nicht als
    // Spieler-IP (Alarm-Check, Collusion, Ring-Tracker, Dashboard).
    // PTH_PROXY_IPS kommagetrennt, die aktuelle zuerst; frühere bleiben für die
    // historischen Sessions drin. Die IPv4-mapped-Form (::ffff:) wird ergänzt.
    'webclient_proxy' => [
        'ips' => array_values(array_unique(array_merge(...array_map(
            fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? [$ip, '::ffff:' . $ip] : [$ip],
            array_values(array_filter(array_map('trim', explode(',', (string) env('PTH_PROXY_IPS', '')))))
        ) ?: [[]]))),
    ],

    // Admin-Bot für Live-Aktionen über die WebSocket-Schnittstelle des
    // Game-Servers, siehe App\Services\GameServerAdminClient. Host/Port/Pfad
    // entsprechen dem nginx-Upstream von /pthlive. Das Konto muss in
    // admin_player stehen (wird vom Server nur beim Start gelesen).
    'game_server_admin' => [
        'host'     => env('PTH_ADMIN_BOT_HOST', '10.7.7.150'),
        'port'     => (int) env('PTH_ADMIN_BOT_PORT', 7235),
        'tls'      => (bool) env('PTH_ADMIN_BOT_TLS', false),
        'resource' => env('PTH_ADMIN_BOT_RESOURCE', '/pthlive'),
        'origin'   => env('PTH_ADMIN_BOT_ORIGIN', 'http://www.pokerth.net'),
        'nick'     => env('PTH_ADMIN_BOT_NICK', ''),
        'password' => env('PTH_ADMIN_BOT_PASSWORD', ''),
        // Webclient 2.2.0 (Typ 0x03): verbindet sich ebenfalls per WebSocket, und
        // der Server verlangt für Webclients keine Mindestversion. Widget-Clients
        // (Typ 0x01) lehnt der offizielle Server seit 2.2.0 ab.
        'build_id' => (int) env('PTH_ADMIN_BOT_BUILD_ID', 0x03020200),
        'timeout'  => (float) env('PTH_ADMIN_BOT_TIMEOUT', 8),
    ],

];
