{{-- Plain text: printed raw ({!! !!}), since HTML escaping would show &amp; in the email. --}}
Security alert for {!! $panel !!}: {!! $title !!}

{!! $details['what'] !!}

When: {!! $details['when'] !!}
@if ($details['ip'])
IP address: {!! $details['ip'] !!}
@endif
@if ($details['browser'])
Browser: {!! $details['browser'] !!}
@endif

What to do: {!! $details['advice'] !!}

Security events: {!! $logUrl !!}

You get these emails because of Settings → Security in {!! $panel !!}.
