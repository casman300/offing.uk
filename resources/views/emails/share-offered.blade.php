<x-mail::message>
# Ahoy,

{{ $offeredBy }} would like to share their calendar with you on Offing, as **{{ $level }}**.

@if ($level === 'Partner')
You'd see everything on their own calendars, apart from private events — those show as just "Busy".
@elseif ($level === 'Full read')
You'd see everything on their own calendars, apart from private events.
@else
You'd see the events they tag you in.
@endif

<x-mail::button :url="$url">
See the offer
</x-mail::button>

Nothing appears in your calendar until you accept, and you can stop seeing it whenever you like. If you weren't expecting this, just decline it — or ignore this email.

What's in the offing,<br>
Offing
</x-mail::message>
