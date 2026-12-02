<?php

use App\Console\Invokes\SeasonSwitch;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->validateCsrfTokens(except: [
            '/ranking/leaderboard/*',
            '/gametable/show',
            '/game/pdb',
        ]);

        // Kein Login-Redirect: die auth-Middleware würde sonst schon vor der
        // AuthenticationException route('login') auflösen (gibt es nicht ->
        // 500). Der 401 kommt aus withExceptions() unten.
        $middleware->redirectGuestsTo(fn () => null);

        // Nach `auth`: User muss noch in admin_player stehen (sonst Logout + 401).
        $middleware->alias(['admin' => \App\Http\Middleware\EnsureAdmin::class]);

        // X-Robots-Tag nur auf Testinstanzen (APP_NOINDEX=true in der .env).
        $middleware->append(\App\Http\Middleware\NoIndex::class);
    })
    ->withSchedule(function (Schedule $schedule) {
        $schedule->call(new SeasonSwitch)->cron('0 0 01 */3 *');
        $schedule->command('attack:check')->cron('*/5 * * * *');
        // Game-Server-Logs/Sessions auf Angriffsmuster (Passwort-Raten,
        // Fuzzing, Test-/XSS-Gastnamen, hängender Server). Funde -> Badge
        // unter Logs, Discord, Mail an GAMESERVER_ALERT_MAIL.
        $schedule->command('gameserver:attack-check')->cron('*/5 * * * *')->withoutOverlapping(10);

        // Stuendlich statt taeglich: die Platte stand am 23.08.2026 bei 95%,
        // und pokerth_access.log waechst unter Angriff um mehrere hundert MB
        // am Tag. Rotiert wird ohnehin nur, was ueber der Groessenschwelle
        // liegt - laeuft der Aufruf leer, kostet er nichts.
        $schedule->command('logs:rotate-nginx')->hourly()->withoutOverlapping();

        // Snapshot des neuesten PokerTH-Releases von GitHub frisch halten. Nach
        // einem Release kann man `php artisan downloads:sync` auch direkt
        // aufrufen, statt bis zum nächsten Lauf zu warten.
        $schedule->command('downloads:sync')->cron('40 4 * * *')->withoutOverlapping();
        // 2x täglich, versetzt zur vollen Stunde – öfter bringt nichts, die
        // Suchmaschinen holen die Sitemap ohnehin nur etwa einmal am Tag ab.
        $schedule->command('sitemap:generate')->cron('20 4,16 * * *');
        // GeoIP-Datenbank fürs Admin-Backend (DB-IP City Lite, erscheint
        // monatlich). Täglich prüfen; lädt nur, wenn der Monat neu ist.
        $schedule->command('geoip:update')->cron('10 5 * * *')->withoutOverlapping();
        // Der File-Cache löscht abgelaufene Einträge nie selbst (nur beim
        // erneuten Lesen desselben Keys) – täglich abgelaufene Dateien entfernen.
        $schedule->command('cache:prune-file')->cron('25 5 * * *')->withoutOverlapping();

        // Backup (loest ~/.local/bin/backup.sh + automysqlbackup ab, Details im
        // Doc-Block von App\Console\Commands\Backup). Alle 4 h nur DB-Dump,
        // unkomprimiert und ohne Table-Lock. Wird der Plattenplatz vorher
        // knapp, packt der Lauf selbst (Notventil in backup:run).
        $schedule->command('backup:run')
            ->cron('0 0,8,12,16,20 * * *')->timezone('Europe/Berlin')
            ->withoutOverlapping(55)
            ->onFailure(fn () => logger()->error('backup:run failed'));

        // 04:00 CEST: schwerer Lauf - Dump + gebuendelte pigz-Kompression aller
        // offenen Dumps + rsync der vier Web-Trees + weekly (Fr) / monthly (1.).
        // Randlage zum Wartungsfenster (05:00-09:30) und im Verkehrstief.
        $schedule->command('backup:run --compress --files')
            ->cron('0 4 * * *')->timezone('Europe/Berlin')
            ->withoutOverlapping(180)
            ->onFailure(fn () => logger()->error('backup:run --compress --files failed'));

        // Die Schwesterseiten bringen ihren eigenen Generator mit, jede kennt
        // nur ihre eigenen Routen und Modelle. Angestossen werden sie hier,
        // weil der Cron ausschliesslich diesen Scheduler aufruft. Zeitlich
        // versetzt, damit nicht vier Läufe gleichzeitig auf der DB liegen.
        //
        // env -i: der schedule:work-Prozess traegt diese .env im Environment
        // (putenv), u. a. DB_DATABASE=pokerth_ranking. Ein per exec() gestarteter
        // Kindprozess erbt das, und phpdotenv der Zielapp ueberschreibt bereits
        // gesetzte Variablen nicht - die App liefe also gegen die falsche DB.
        // Mit leerem Environment (nur PATH fuer php/bash, HOME fuer Tooling)
        // liest jede App ausschliesslich ihre eigene .env.
        foreach ([
            'monthlycup' => '25 4,16 * * *',
            'bbc'        => '30 4,16 * * *',
            'wec'        => '35 4,16 * * *',
        ] as $app => $cron) {
            $schedule->exec("env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/home/devuser bash -c 'cd /var/www/{$app} && php artisan sitemap:generate'")
                ->cron($cron)
                ->withoutOverlapping()
                ->appendOutputTo(storage_path("logs/sitemap-{$app}.log"))
                ->onFailure(fn () => logger()->error("sitemap:generate failed for {$app}"));
        }

        // BBC: 1000/2000/3000-Games-Awards automatisch vergeben (nur additiv).
        // Nach dem Ende des Spieltags (01:00) und vor dem schweren Backup um 04:00.
        // env -i aus demselben Grund wie oben.
        $schedule->exec("env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/home/devuser bash -c 'cd /var/www/bbc && php artisan awards:games'")
            ->cron('15 3 * * *')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/awards-bbc.log'))
            ->onFailure(fn () => logger()->error('awards:games failed for bbc'));
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Das Backend hat keine Login-Route (Anmeldung im Vue-Frontend), der
        // Standard-Redirect auf route('login') endete deshalb als 500. Nicht
        // eingeloggt = immer 401, auch für normale Browser-Aufrufe.
        $exceptions->render(function (AuthenticationException $e) {
            return response()->json(['success' => false, 'msg' => 'Unauthenticated.'], 401);
        });
    })->create();
