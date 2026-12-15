<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Einmal-Import des alten Lobby-Chat-Mitschnitts (JSON Lines, eine Zeile je
 * Nachricht: {ch, msg, name, pid, time, ts[, muted]}) in lobby_chat_log, in
 * die der Game-Server seit dem Umzug auf die neue VM selbst schreibt.
 *
 * - sent_at: Server-Ortszeit (Europe/Berlin) wie server_log.logged_at; die
 *   Datei hat UTC-Epoch `ts`.
 * - run_id/session_no bleiben NULL, die gibt es im Dateiformat nicht.
 * - Idempotent: je (player_id, sent_at, message) wird nur die Anzahl
 *   eingefügt, die über den schon in der Tabelle stehenden Zeilen liegt.
 *   Doppelte Nachrichten in derselben Sekunde (Spam) bleiben dabei erhalten,
 *   und Überschneidungen mit dem, was der neue Server schon geschrieben hat,
 *   werden nicht doppelt importiert.
 * - Ohne --commit nur Probelauf.
 */
class ImportLobbyChatLog extends Command
{
  protected $signature = 'chat:import-log
                          {files?* : JSON-Lines-Dateien, Standard: <lobby_chat_log>.1 und <lobby_chat_log>}
                          {--purge : Vorher alle Zeilen löschen, die nicht zu Runs ab --keep-from-run gehören}
                          {--keep-from-run= : run_id des Live-Runs auf der neuen VM; dessen Zeilen (und spätere) bleiben bei --purge}
                          {--until= : Nur Dateizeilen vor diesem Zeitpunkt (Ortszeit, z.B. "2026-12-14 08:00:00")}
                          {--tz=Europe/Berlin : Zeitzone für sent_at}
                          {--commit : Wirklich schreiben, sonst nur Probelauf}';

  protected $description = 'Import the old lobby-chat.log JSON lines into lobby_chat_log';

  public function handle(): int
  {
    $base = config('services.lobby_chat_log');
    $files = $this->argument('files') ?: [$base . '.1', $base];
    $tz = new \DateTimeZone($this->option('tz'));
    $until = $this->option('until');
    $commit = (bool) $this->option('commit');

    // 1. Dateien lesen
    $rows = [];
    $skipped = 0;
    foreach ($files as $file) {
      if (!is_readable($file)) {
        $this->warn("übersprungen (nicht lesbar): $file");
        continue;
      }
      $n = 0;
      foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $r = json_decode($line, true);
        if (!is_array($r) || !isset($r['msg'], $r['ts'], $r['pid'], $r['name']) || ($r['ch'] ?? 'lobby') !== 'lobby') {
          $skipped++;
          continue;
        }
        $sentAt = (new \DateTimeImmutable('@' . (int) $r['ts']))->setTimezone($tz)->format('Y-m-d H:i:s');
        if ($until !== null && $sentAt >= $until) continue;
        $rows[] = [
          'sent_at'      => $sentAt,
          'player_id'    => (int) $r['pid'],
          'player_name'  => mb_substr((string) $r['name'], 0, 64),
          'message'      => mb_strcut((string) $r['msg'], 0, 128, 'UTF-8'),
          'shadow_muted' => !empty($r['muted']) ? 1 : 0,
          '_ts'          => (int) $r['ts'],
        ];
        $n++;
      }
      $this->line("$file: $n Zeilen");
    }
    if (!$rows) {
      $this->error('Keine Zeilen gefunden.');
      return self::FAILURE;
    }
    usort($rows, fn ($a, $b) => $a['_ts'] <=> $b['_ts']);
    $from = $rows[0]['sent_at'];
    $to = end($rows)['sent_at'];
    $this->line(sprintf('Datei gesamt: %d Nachrichten, %s … %s (%s), %d verworfen', count($rows), $from, $to, $tz->getName(), $skipped));

    // 2. Purge-Plan
    $purge = $this->option('purge');
    $keepFrom = $this->option('keep-from-run');
    $purgeQuery = null;
    if ($purge) {
      $purgeQuery = DB::table('lobby_chat_log');
      if ($keepFrom !== null) {
        $purgeQuery->where(fn ($w) => $w->whereNull('run_id')->orWhere('run_id', '<', (int) $keepFrom));
      }
      $keepCount = DB::table('lobby_chat_log')->count() - (clone $purgeQuery)->count();
      $this->line(sprintf('Purge: %d Zeilen löschen, %d behalten%s', (clone $purgeQuery)->count(), $keepCount,
        $keepFrom !== null ? " (run_id >= $keepFrom)" : ''));
      if ($keepFrom === null && DB::table('lobby_chat_log')->whereNotNull('run_id')
          ->where('sent_at', '>', now()->subMinutes(30))->exists()) {
        $this->error('Es gibt frische Zeilen des laufenden Servers - --keep-from-run=<run_id> angeben, sonst gehen echte Nachrichten verloren.');
        return self::FAILURE;
      }
    }

    // 3. Diff gegen den Bestand (nach Purge) im Zeitraum der Datei
    $existing = [];
    $q = DB::table('lobby_chat_log')->whereBetween('sent_at', [$from, $to]);
    if ($purge && $keepFrom !== null) $q->where('run_id', '>=', (int) $keepFrom);
    elseif ($purge) $q->whereRaw('0 = 1');
    foreach ($q->get(['player_id', 'sent_at', 'message']) as $e) {
      $k = $e->player_id . "\0" . $e->sent_at . "\0" . $e->message;
      $existing[$k] = ($existing[$k] ?? 0) + 1;
    }
    $insert = [];
    foreach ($rows as $r) {
      $k = $r['player_id'] . "\0" . $r['sent_at'] . "\0" . $r['message'];
      if (!empty($existing[$k])) {
        $existing[$k]--;
        continue;
      }
      unset($r['_ts']);
      $insert[] = $r;
    }
    $this->line(sprintf('Einzufügen: %d (schon vorhanden: %d, davon shadow-muted: %d)',
      count($insert), count($rows) - count($insert), count(array_filter($insert, fn ($r) => $r['shadow_muted']))));

    if (!$commit) {
      $this->info('Probelauf - nichts geschrieben. Mit --commit ausführen.');
      return self::SUCCESS;
    }

    DB::transaction(function () use ($purgeQuery, $insert) {
      if ($purgeQuery) $purgeQuery->delete();
      foreach (array_chunk($insert, 500) as $chunk) DB::table('lobby_chat_log')->insert($chunk);
    });
    $this->info(sprintf('Fertig: %d Zeilen importiert, Tabelle hat jetzt %d.', count($insert), DB::table('lobby_chat_log')->count()));
    return self::SUCCESS;
  }
}
