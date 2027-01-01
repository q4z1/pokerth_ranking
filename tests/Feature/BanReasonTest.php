<?php

namespace Tests\Feature;

use App\Mail\PlayerBanned;
use App\Models\User;
use App\Services\GameServerAdminClient;
use App\Services\ReportStats;
use App\Support\BanReason;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Ban/Kickban mit Pflicht-Grund und Mail; nur gegen sqlite im Speicher. */
class BanReasonTest extends TestCase
{
  protected function setUp(): void
  {
    parent::setUp();
    $this->assertSame('sqlite', DB::connection()->getDriverName());
    $this->assertSame(':memory:', DB::connection()->getDatabaseName());

    Schema::create('player', function ($t) {
      $t->increments('player_id');
      $t->string('username');
      $t->string('email')->default('');
      $t->integer('active')->default(1);
      $t->dateTime('created')->nullable();
      $t->dateTime('last_login')->nullable();
    });
    Schema::create('admin_player', fn ($t) => $t->integer('admin_idplayer'));
    (require database_path('migrations/2026_11_19_130000_create_admin_action_table.php'))->up();
    DB::table('player')->insert([
      ['player_id' => 1, 'username' => 'admin', 'email' => 'admin@example.com', 'active' => 1],
      ['player_id' => 2, 'username' => 'Tom &amp; Co', 'email' => 'tom@example.com', 'active' => 1],
      ['player_id' => 3, 'username' => 'nomail', 'email' => 'deleted', 'active' => 1],
    ]);
    DB::table('admin_player')->insert(['admin_idplayer' => 1]);

    $stats = $this->mock(ReportStats::class);
    $stats->shouldReceive('resolveOpenReports')->andReturn(0);
    $stats->shouldReceive('reportTotals')->andReturn([]);

    $admin = new User();
    $admin->id = 1;
    $admin->name = 'admin';
    $this->actingAs($admin);
    config(['mail.from.address' => 'noreply@example.com']);
    Mail::fake();
    // APP_URL enthält /pthranking; im Test gibt es kein Unterverzeichnis.
    URL::forceRootUrl('http://localhost');
  }

  private function ban(int $id, array $data)
  {
    return $this->post("/banlist/$id", ['action' => 'ban'] + $data)->assertOk();
  }

  private function gameServer(array $result): void
  {
    $this->mock(GameServerAdminClient::class)->shouldReceive('kickban')->andReturn($result);
  }

  private function details(): array
  {
    return json_decode(DB::table('admin_action')->orderByDesc('id')->value('details'), true);
  }

  public static function reasons(): array
  {
    return array_map(fn ($r) => [$r], array_column(
      array_filter(BanReason::cases(), fn ($r) => $r->sendsMail()), null, 'value'));
  }

  #[DataProvider('reasons')]
  public function test_every_reason_has_its_own_mail(BanReason $reason): void
  {
    $mail = new PlayerBanned('Tom & "Co"', $reason);
    $mail->assertSeeInText('Hello Tom & "Co",');
    $mail->assertSeeInText('Reason: ');
    $mail->assertSeeInText($reason->rulesUrl());
    $mail->assertDontSeeInText('&quot;');
    // Rückfragen nur bei Gründen aus den Chat Rules.
    $reply = 'just reply to this email';
    $reason->rulesTitle() === 'Ranking Rules' ? $mail->assertDontSeeInText($reply) : $mail->assertSeeInText($reply);
    $this->assertStringNotContainsString("\n\n\n", $mail->render());

  }

  #[DataProvider('reasons')]
  public function test_ban_sends_mail_and_stores_reason(BanReason $reason): void
  {
    $this->ban(2, ['reason' => $reason->value])->assertJson(['success' => true, 'mail' => 'sent']);
    Mail::assertSent(PlayerBanned::class, fn ($m) => $m->hasTo('tom@example.com')
      && $m->reason === $reason && $m->username === 'Tom & Co');
    Mail::assertSentCount(1);
    $this->assertSame($reason->value, $this->details()['reason']);
    $this->assertSame($reason->label(), $this->get('/banlist')->json('list.0.reason'));
  }

  public function test_ban_evasion_sends_no_mail(): void
  {
    $this->gameServer(['ok' => true, 'code' => 'accepted', 'msg' => 'kicked']);
    $this->ban(2, ['reason' => 'ban_evasion'])->assertJson(['success' => true, 'mail' => null]);
    $this->assertSame('ban_evasion', $this->details()['reason']);
    $this->assertSame(BanReason::BanEvasion->label(), $this->get('/banlist')->json('list.0.reason'));
    $this->post('/players/kickban', ['player_id' => 3, 'reason' => 'ban_evasion'])->assertJson(['success' => true, 'mail' => null]);
    Mail::assertNothingSent();
  }

  public function test_ban_without_valid_reason_changes_nothing(): void
  {
    foreach ([[], ['reason' => ''], ['reason' => 'because I can']] as $data) {
      $this->ban(2, $data)->assertJson(['success' => false]);
      $this->post('/players/kickban', ['player_id' => 2] + $data)->assertJson(['success' => false]);
    }
    $this->assertSame(1, (int) DB::table('player')->where('player_id', 2)->value('active'));
    $this->assertSame(0, DB::table('admin_action')->count());
    Mail::assertNothingSent();
  }

  public function test_kickban_after_ban_sends_no_second_mail(): void
  {
    $this->gameServer(['ok' => true, 'code' => 'accepted', 'msg' => 'kicked']);
    $this->ban(2, ['reason' => 'spam']);
    $this->post('/players/kickban', ['player_id' => 2, 'reason' => 'insult'])->assertJson(['success' => true, 'mail' => 'skipped']);
    Mail::assertSentCount(1);
  }

  public function test_kickban_sends_mail(): void
  {
    $this->gameServer(['ok' => true, 'code' => 'accepted', 'msg' => 'kicked']);
    $this->post('/players/kickban', ['player_id' => 2, 'reason' => 'insult'])->assertJson(['success' => true, 'mail' => 'sent']);
    Mail::assertSent(PlayerBanned::class, fn ($m) => $m->reason === BanReason::Insult);
    $this->assertSame('insult', $this->details()['reason']);
  }

  public function test_failed_kickban_and_guests_get_no_mail(): void
  {
    $this->gameServer(['ok' => false, 'code' => 'not_online', 'msg' => 'not online']);
    $this->post('/players/kickban', ['player_id' => 2, 'reason' => 'spam'])->assertJson(['success' => false, 'code' => 'not_online', 'mail' => null]);
    $this->gameServer(['ok' => true, 'code' => 'accepted', 'msg' => 'kicked']);
    $this->post('/players/kickban', ['nick' => 'Guest12', 'reason' => 'spam'])->assertJson(['success' => true, 'mail' => null]);
    $this->assertSame('spam', $this->details()['reason']);
    Mail::assertNothingSent();
  }

  public function test_missing_address_and_mail_failure_keep_the_ban(): void
  {
    $this->ban(3, ['reason' => 'spam'])->assertJson(['success' => true, 'mail' => 'no_address']);
    Mail::assertNothingSent();
    Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
    $this->ban(2, ['reason' => 'spam'])->assertJson(['success' => true, 'mail' => 'failed']);
    $this->assertSame(2, DB::table('player')->where('active', ReportStats::PLAYER_BANNED)->count());
  }

  public function test_unban_clears_the_stored_reason(): void
  {
    $this->ban(2, ['reason' => 'spam']);
    $this->post('/banlist/2', ['action' => 'unban'])->assertJson(['success' => true]);
    // Bann direkt auf dem Game-Server, ohne Grund im Backend.
    DB::table('player')->where('player_id', 2)->update(['active' => ReportStats::PLAYER_BANNED]);
    $this->assertNull($this->get('/banlist')->json('list.0.reason'));
  }

  public function test_reason_list_needs_login(): void
  {
    $this->assertCount(count(BanReason::cases()), $this->get('/ban-reasons')->assertOk()->json('list'));
    auth()->logout();
    $this->assertNotSame(200, $this->getJson('/ban-reasons')->status());
  }
}
