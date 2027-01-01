{{-- Reiner Text: Ausgaben unescaped, sonst stehen HTML-Entities in der Mail. --}}
Hello {!! $username !!},

your account on the PokerTH internet server has been banned by a moderator.

@yield('reason')

You can read the full {!! $rulesTitle !!} here:
{!! $rulesUrl !!}
@section('contact')

If anything is unclear, just reply to this email.
@show

Your PokerTH team
https://www.pokerth.net
