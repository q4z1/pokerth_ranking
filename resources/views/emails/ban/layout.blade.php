{{-- Reiner Text: Ausgaben unescaped, sonst stehen HTML-Entities in der Mail. --}}
Hello {!! $username !!},

your account on the PokerTH internet server has been banned by a moderator.

@yield('reason')

@section('rules')
You can read the full {!! $rulesTitle !!} here:
{!! $rulesUrl !!}
@show

@section('contact')
If you think this is a mistake, you can contact us. You will find the address here:
https://www.pokerth.net/imprint
@show

Your PokerTH team
https://www.pokerth.net
