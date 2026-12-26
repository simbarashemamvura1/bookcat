<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Your refund</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#18181b;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;padding:24px 12px;">
    <tr>
        <td align="center">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;">
                <tr>
                    <td style="padding:0 0 16px 0;font-size:20px;font-weight:bold;">Bookcat</td>
                </tr>
                <tr>
                    <td style="background:#ffffff;border-radius:8px;padding:24px;">
                        <h1 style="margin:0 0 8px 0;font-size:22px;">Your refund has been issued</h1>
                        <p style="margin:0 0 16px 0;font-size:15px;line-height:22px;">
                            Hi {{ $buyerName }}, we have refunded part or all of your order <strong>{{ $reference }}</strong>.
                            @if($eventCancelled) The event was cancelled. @endif
                        </p>

                        <p style="margin:0 0 4px 0;font-size:18px;font-weight:bold;">{{ $eventTitle }}</p>
                        @if($when)<p style="margin:0;font-size:15px;">{{ $when }}</p>@endif

                        <p style="margin:16px 0 4px 0;font-size:15px;font-weight:bold;">Refunded tickets</p>
                        @foreach($rows as $row)
                            <p style="margin:0 0 6px 0;font-size:14px;line-height:20px;">
                                {{ $row['name'] }}<br>
                                <span style="color:#52525b;">{{ $row['seat'] }}</span>
                            </p>
                        @endforeach

                        @if(! $free)
                            @if($tax)
                                <p style="margin:12px 0 0 0;font-size:14px;color:#52525b;">Ticket price: {{ $price }}</p>
                                <p style="margin:0;font-size:14px;color:#52525b;">{{ $taxLabel }}: {{ $tax }}</p>
                            @endif
                            <p style="margin:{{ $tax ? '0' : '12px' }} 0 0 0;font-size:16px;font-weight:bold;">Total refunded: {{ $amount }}</p>
                            <p style="margin:10px 0 0 0;font-size:14px;line-height:20px;color:#52525b;">
                                The money goes back to the card you paid with. Your bank usually shows it within 5 to 10 business days.
                            </p>
                        @endif

                        <p style="margin:12px 0 0 0;font-size:14px;line-height:20px;color:#52525b;">
                            The refunded tickets no longer work for entry.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
