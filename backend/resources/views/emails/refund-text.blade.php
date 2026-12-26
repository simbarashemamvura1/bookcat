Your refund has been issued

Hi {{ $buyerName }}, we have refunded part or all of your order {{ $reference }}.
@if($eventCancelled)
The event was cancelled.
@endif

{{ $eventTitle }}
@if($when){{ $when }}
@endif

Refunded tickets:
@foreach($rows as $row)
- {{ $row['name'] }}, {{ $row['seat'] }}
@endforeach

@if(! $free)
@if($tax)
Ticket price: {{ $price }}
{{ $taxLabel }}: {{ $tax }}
@endif
Total refunded: {{ $amount }}

The money goes back to the card you paid with. Your bank usually shows it within 5 to 10 business days.
@endif

The refunded tickets no longer work for entry.
