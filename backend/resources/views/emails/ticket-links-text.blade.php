Your tickets

Someone asked for the links to the tickets booked with this email address.
Open a link to see the ticket and its QR code.

@foreach($groups as $group)
{{ $group['title'] }}
@if($group['when']){{ $group['when'] }}
@endif
@if($group['venueName']){{ $group['venueName'] }}
@endif

@foreach($group['tickets'] as $ticket)
{{ $ticket['name'] }}
{{ $ticket['seat'] }}
{{ $ticket['url'] }}

@endforeach
@endforeach
If you did not ask for this email, you can ignore it.
Anyone with a link can use that ticket, so do not share these links publicly.