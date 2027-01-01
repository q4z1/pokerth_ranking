<?php

namespace App\Mail;

use App\Support\BanReason;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/** Mail an einen gebannten Spieler; der Text hängt am Grund (BanReason::mailView()). */
class PlayerBanned extends Mailable
{
  public function __construct(public string $username, public BanReason $reason)
  {
  }

  public function envelope(): Envelope
  {
    return new Envelope(
      from: new Address(config('mail.from.address'), 'PokerTH'),
      subject: 'Your PokerTH account has been banned',
    );
  }

  public function content(): Content
  {
    return new Content(text: $this->reason->mailView(), with: [
      'rulesTitle' => $this->reason->rulesTitle(),
      'rulesUrl'   => $this->reason->rulesUrl(),
    ]);
  }

  /** Verhindert Abwesenheitsnotizen als Antwort. */
  public function headers(): Headers
  {
    return new Headers(text: ['Auto-Submitted' => 'auto-generated']);
  }
}
