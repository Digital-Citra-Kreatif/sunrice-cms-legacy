{{-- Plain text: printed raw ({!! !!}), since HTML escaping would show &amp; in the email. --}}
{!! $what !!}

When: {!! $when !!}
@if ($ip)
IP address: {!! $ip !!}
@endif
@if ($browser)
Browser: {!! $browser !!}
@endif

If this was you, there's nothing to do.

If it wasn't, change your password now and tell an administrator of {!! $panel !!}:
{!! $resetUrl !!}
