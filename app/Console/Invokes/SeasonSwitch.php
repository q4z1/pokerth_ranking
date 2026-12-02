<?php

namespace App\Console\Invokes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SeasonSwitch {

    private $season;
    private $tables;

    public function __invoke()
    {
        // @TODO: parameter: --test=true - test run
        // @TODO: parameter: --season=2021-03 - die vorige season
        $this->season = $this->get_season(intval(date("Y")), intval(date("m")));
        $this->tables = ['game', 'game_has_player', 'player_ranking', 'suspended_nicknames'];
        $this->purge_stale_open_games();
        $this->create_tables();
        $this->copy_tables();
        $this->cleanup();
        $this->forget_season_lists();
        echo date("Y-m-d H:i:s") . " : Ending Season {$this->season}.\n";
        return;
    }

    public function run()
    {
        // @TODO: parameter: --test=true - test run
        // @TODO: parameter: --season=2021-03 - die vorige season
        $this->season = $this->get_season(intval(date("Y")), intval(date("m")));
        $this->tables = ['game', 'game_has_player', 'player_ranking', 'suspended_nicknames'];
        $this->purge_stale_open_games();
        $this->create_tables();
        $this->copy_tables();
        $this->cleanup();
        $this->forget_season_lists();
        echo date("Y-m-d H:i:s") . " : Ending Season {$this->season}.\n";
        return;
    }

    /**
     * Die zwischengespeicherten Season-Listen verwerfen.
     *
     * Sie entstehen aus den Tabellennamen in pokerth_seasons und sind das
     * Einzige im Cache, das ein Season-Wechsel veraltet – die Season-Daten
     * selbst ändern sich nach dem Wechsel nicht mehr.
     *
     * Vorher stand hier Cache::forget('seasons'). Diesen Schlüssel schreibt
     * niemand; die Listen liegen unter 'player_seasons_<db>' (PlayerController
     * Konstruktor) und 'gseasons_<db>' (getLeaderboard). Aufgeräumt wurden sie
     * bislang nur als Nebenwirkung des Cache::flush() im Lesepfad.
     */
    private function forget_season_lists(){
        $seasonsDb = config('database.connections.seasons.database');
        Cache::forget('player_seasons_' . $seasonsDb);
        Cache::forget('gseasons_' . $seasonsDb);
    }

    /**
     * Abgebrochene / hängengebliebene Spiele (end_time NULL) entfernen, bevor
     * kopiert wird. cleanup() löscht nur beendete Spiele, offene überlebten
     * daher jeden Wechsel und landeten in JEDER späteren Season-Kopie erneut
     * (~1700 je Season, bis Kai sie Ende Nov. 2026 von Hand gelöscht hat).
     * Älter als 24 h = kann nicht mehr laufen; Spiele, die um Mitternacht
     * gerade laufen, bleiben stehen und werden in der neuen Season beendet.
     */
    private function purge_stale_open_games(){
        $cutoff = date('Y-m-d H:i:s', strtotime('-24 hours'));
        $ghp = DB::delete("DELETE FROM `pokerth_ranking`.`game_has_player` WHERE `end_time` IS NULL AND `start_time` < ?", [$cutoff]);
        $game = DB::delete("DELETE FROM `pokerth_ranking`.`game` WHERE `end_time` IS NULL AND `start_time` < ?", [$cutoff]);
        echo date("Y-m-d H:i:s") . " : Purged stale open games: {$game} game, {$ghp} game_has_player rows.\n";
    }

    private function create_tables(){
        DB::statement(
            "DELETE FROM `pokerth_ranking`.`player` WHERE `player_id` NOT IN(SELECT `player_id` FROM `pokerth_ranking`.`player_ranking`) AND `created` < ?",
            [date('Y-m-d H:i:s', strtotime('-12 hours'))]
        );
        foreach($this->tables as $table){
            DB::statement("CREATE TABLE `pokerth_seasons`.`{$this->season}_{$table}` LIKE `pokerth_ranking`.`{$table}`;");
        }
    }

    private function copy_tables(){
        foreach($this->tables as $table){
            DB::statement("INSERT INTO `pokerth_seasons`.`{$this->season}_{$table}` SELECT * FROM `pokerth_ranking`.`{$table}`;");
        }
    }

    private function cleanup(){
        DB::statement("TRUNCATE `pokerth_ranking`.`suspended_nicknames`;"); // @TODO: delete vor letzter season
        DB::statement("UPDATE `pokerth_ranking`.`player_ranking` SET `final_score` = 0, `points_sum` = 0, `average_score` = 0, `season_games` = 0;"); // @TODO: calc der points seit beginn der season und rückwirkend für die ganze letzte season
        DB::statement("DELETE FROM `pokerth_ranking`.`game` WHERE `end_time` IS NOT NULL"); // @TODO: delete vor letzter season
        DB::statement("DELETE FROM `pokerth_ranking`.`game_has_player` WHERE `end_time` IS NOT NULL"); // @TODO: delete vor letzter season
    }

    private function get_season($year, $month){
        $year = ($month === 1) ? $year - 1 : $year;
        $season =  ($month === 1) ? 4 : round($month / 3);
        if($year === 2021) $season--; // @INFO: Exception for first season of 2021 - can be removed Jan 01, 2022 earliest
        return $year . "_" . $season;
    }

}
