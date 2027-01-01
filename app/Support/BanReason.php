<?php

namespace App\Support;

/**
 * Auswählbare Ban-Gründe (kein Freitext). Grundlage sind die Regelseiten
 * /ranking-rules und /chat-rules; die Chat-Regeln gelten laut Seite auch für
 * Avatare, Tisch- und Spielernamen. Ausnahme ist die Bann-Umgehung: sie liegt im
 * Ermessen der Admins, steht auf keiner Regelseite und löst keine Mail aus.
 *
 * Zu jedem anderen Grund gehört die Mail-Vorlage resources/views/emails/ban/<value>.blade.php.
 * Die Werte stehen im Audit-Log (admin_action.details) und dürfen sich deshalb
 * nicht mehr ändern.
 */
enum BanReason: string
{
  case MultiAccount = 'multi_account';
  case SameHousehold = 'same_household';
  case OffensiveLanguage = 'offensive_language';
  case Politics = 'politics';
  case Spam = 'spam';
  case Advertising = 'advertising';
  case Insult = 'insult';
  case Harassment = 'harassment';
  case CardAnnouncing = 'card_announcing';
  case Avatar = 'avatar';
  case TableName = 'table_name';
  case PlayerName = 'player_name';
  case BanEvasion = 'ban_evasion';

  /** Anzeigename im Backend. */
  public function label(): string
  {
    return match ($this) {
      self::MultiAccount      => 'Cheating: several accounts at one table',
      self::SameHousehold     => 'Cheating: same household / friends at one ranking table',
      self::OffensiveLanguage => 'Racial, religious or sexual language',
      self::Politics          => 'Politics in chat',
      self::Spam              => 'Spam / flooding',
      self::Advertising       => 'Links / advertising',
      self::Insult            => 'Insults / disruptive behavior',
      self::Harassment        => 'Hitting on other players',
      self::CardAnnouncing    => 'Announcing cards during a hand',
      self::Avatar            => 'Inappropriate avatar',
      self::TableName         => 'Inappropriate table name',
      self::PlayerName        => 'Inappropriate player name',
      self::BanEvasion        => 'Ban evasion: new account after a ban',
    };
  }

  /** Gruppe in der Auswahl. */
  public function group(): string
  {
    return $this === self::BanEvasion ? 'Other' : $this->rulesTitle();
  }

  /** Regelseite, auf die sich der Grund stützt. */
  public function rulesTitle(): string
  {
    return $this->isRankingRule() ? 'Ranking Rules' : 'Chat Rules';
  }

  public function rulesUrl(): string
  {
    return 'https://www.pokerth.net/' . ($this->isRankingRule() ? 'ranking-rules' : 'chat-rules');
  }

  /** Bekommt der Spieler bei diesem Grund eine Mail? */
  public function sendsMail(): bool
  {
    return $this !== self::BanEvasion;
  }

  public function mailView(): string
  {
    return 'emails.ban.' . $this->value;
  }

  private function isRankingRule(): bool
  {
    return $this === self::MultiAccount || $this === self::SameHousehold;
  }

  /** @return list<array{value:string,label:string,group:string,mail:bool}> */
  public static function options(): array
  {
    return array_map(fn (self $r) => [
      'value' => $r->value, 'label' => $r->label(), 'group' => $r->group(), 'mail' => $r->sendsMail(),
    ], self::cases());
  }
}
